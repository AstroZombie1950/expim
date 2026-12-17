<?php
declare(strict_types=1);

namespace Expim;

use PDO;
use RuntimeException;

/**
 * ИИ-ассистент: чат с моделью OpenAI, у которой есть один инструмент —
 * SQL-запрос к базе только на чтение.
 *
 * Модель сама решает, какие данные ей нужны, пишет SELECT, получает строки
 * и отвечает. Каждый выполненный запрос сохраняется вместе с ответом
 * и показывается пользователю: цифре ассистента можно не верить на слово,
 * а проверить, откуда она взялась.
 *
 * Защита базы — в три слоя, ни один не полагается на «модель так не сделает»:
 *   1. отдельное соединение с PRAGMA query_only — SQLite сам отклонит запись;
 *   2. разрешён один оператор SELECT/WITH, запрещены ATTACH, PRAGMA и т. п.;
 *   3. таблицы с паролями, ключами и попытками входа недоступны.
 */
final class Assistant
{
	private const API = 'https://api.openai.com/v1';
	private const MAX_STEPS = 6;
	private const MAX_ROWS = 200;
	private const HIDDEN_TABLES = ['users', 'api_credentials', 'login_attempts', 'settings', 'assistant_messages', 'sqlite_master', 'sqlite_schema', 'sqlite_temp_master'];

	/** Предпочтительные модели — первая доступная по ключу станет моделью по умолчанию. */
	private const PREFERRED = ['gpt-5.4-mini', 'gpt-5-mini', 'gpt-5.4', 'gpt-5.6-luna', 'gpt-5', 'gpt-4.1-mini', 'gpt-4o-mini', 'gpt-4.1', 'gpt-4o'];

	public function __construct(private readonly Db $db, private readonly ?string $dbPath = null)
	{
	}

	// ─────────────────────────── Ключ ───────────────────────────

	/**
	 * Живая проверка ключа: список моделей OpenAI. Запрос бесплатный
	 * и заодно говорит, какие модели этому ключу доступны.
	 */
	public static function checkKey(string $key): array
	{
		$fmt = KeyValidator::openaiFormat($key);
		if ($fmt !== null) {
			return ['status' => 'invalid', 'message' => 'Ключ не принят: неверный формат', 'fields' => ['secret' => $fmt], 'notes' => [], 'details' => []];
		}
		try {
			[$code, $body] = self::http('GET', '/models', trim($key), null, 15);
		} catch (RuntimeException $e) {
			return [
				'status' => 'warning', 'message' => 'Формат верный, но OpenAI не ответил',
				'notes' => ['Сервер не смог связаться с OpenAI: ' . $e->getMessage(), 'Ключ сохранён — попробуйте проверить позже'],
				'details' => ['models' => []],
			];
		}
		if ($code === 401) {
			return ['status' => 'invalid', 'message' => 'OpenAI не принял ключ', 'fields' => ['secret' => 'Ключ отозван или скопирован не полностью'], 'notes' => [], 'details' => []];
		}
		if ($code === 429) {
			return [
				'status' => 'warning', 'message' => 'Ключ принят, но OpenAI ограничил запросы',
				'notes' => ['Ответ 429: закончился баланс или превышен лимит. Проверьте Billing в кабинете OpenAI'],
				'details' => ['models' => []],
			];
		}
		if ($code !== 200) {
			return [
				'status' => 'warning', 'message' => "OpenAI ответил кодом {$code}",
				'notes' => [self::errorText($body) ?? 'Попробуйте позже'], 'details' => ['models' => []],
			];
		}
		$ids = array_column($body['data'] ?? [], 'id');
		$models = array_values(array_filter($ids, static fn(string $id): bool =>
			(bool) preg_match('/^(gpt-|o\d)/', $id)
			&& !preg_match('/(audio|realtime|transcribe|tts|image|search|instruct|codex|embedding)/', $id)));
		usort($models, static function (string $a, string $b): int {
			$pa = array_search($a, self::PREFERRED, true);
			$pb = array_search($b, self::PREFERRED, true);
			return [$pa === false ? 99 : $pa, $a] <=> [$pb === false ? 99 : $pb, $b];
		});
		if (!$models) {
			return ['status' => 'warning', 'message' => 'Ключ рабочий, но чат-моделей в нём нет', 'notes' => ['Проверьте права проекта в кабинете OpenAI'], 'details' => ['models' => []]];
		}
		return [
			'status' => 'valid',
			'message' => 'Ключ принят: OpenAI подтвердил доступ',
			'notes' => ['Доступно моделей: ' . count($models), 'По умолчанию — ' . $models[0] . '. Сменить можно в чате'],
			'details' => ['models' => $models],
		];
	}

	// ─────────────────────────── Чат ───────────────────────────

	public function ask(string $question, string $apiKey, string $model): array
	{
		$question = trim($question);
		if ($question === '') {
			throw new ValidationError('Напишите вопрос', ['question' => 'Напишите вопрос']);
		}
		if (mb_strlen($question) > 2000) {
			throw new ValidationError('Слишком длинный вопрос', ['question' => 'Не длиннее 2000 символов']);
		}

		$messages = [['role' => 'system', 'content' => $this->systemPrompt()]];
		// контекст разговора: последние реплики, без технических подробностей
		$history = array_reverse($this->db->all('SELECT role, content FROM assistant_messages ORDER BY id DESC LIMIT 10'));
		foreach ($history as $h) {
			$messages[] = ['role' => $h['role'], 'content' => $h['content']];
		}
		$messages[] = ['role' => 'user', 'content' => $question];

		$tools = [[
			'type' => 'function',
			'function' => [
				'name' => 'run_sql',
				'description' => 'Выполнить один SELECT к базе SQLite управленческого учёта. Только чтение. Возвращает до 200 строк.',
				'parameters' => [
					'type' => 'object',
					'properties' => [
						'purpose' => ['type' => 'string', 'description' => 'Зачем этот запрос, одной фразой по-русски — её увидит пользователь'],
						'query' => ['type' => 'string', 'description' => 'SQL-запрос SELECT или WITH … SELECT'],
					],
					'required' => ['purpose', 'query'],
					'additionalProperties' => false,
				],
			],
		]];

		$steps = [];
		$usage = ['prompt' => 0, 'completion' => 0, 'reasoning' => 0, 'calls' => 0];
		$answer = null;
		$started = microtime(true);
		$effort = true;

		for ($i = 0; $i < self::MAX_STEPS + 1; $i++) {
			$payload = [
				'model' => $model,
				'messages' => $messages,
				'tools' => $tools,
				// у reasoning-моделей лимит покрывает и размышления, поэтому с запасом
				'max_completion_tokens' => 6000,
			];
			if ($i === self::MAX_STEPS) {
				$payload['tool_choice'] = 'none';   // последний шаг — только ответ
			}
			if ($effort && self::isReasoning($model)) {
				$payload['reasoning_effort'] = 'low';
			}

			[$code, $body] = self::http('POST', '/chat/completions', $apiKey, $payload, 90);
			if ($code === 400 && $effort && str_contains((string) self::errorText($body), 'reasoning_effort')) {
				$effort = false;   // модель не знает этого параметра — повторяем без него
				$i--;
				continue;
			}
			if ($code !== 200) {
				throw new ValidationError(self::humanError($code, $body), [], 502);
			}

			$usage['calls']++;
			$usage['prompt'] += (int) ($body['usage']['prompt_tokens'] ?? 0);
			$usage['completion'] += (int) ($body['usage']['completion_tokens'] ?? 0);
			$usage['reasoning'] += (int) ($body['usage']['completion_tokens_details']['reasoning_tokens'] ?? 0);

			$msg = $body['choices'][0]['message'] ?? [];
			$calls = $msg['tool_calls'] ?? [];
			if (!$calls) {
				$answer = trim((string) ($msg['content'] ?? ''));
				if ($answer === '' && ($body['choices'][0]['finish_reason'] ?? '') === 'length') {
					$answer = 'Модель не уложилась в лимит ответа. Попробуйте сузить вопрос.';
				}
				break;
			}

			$messages[] = ['role' => 'assistant', 'content' => $msg['content'] ?? null, 'tool_calls' => $calls];
			foreach ($calls as $call) {
				$args = json_decode((string) ($call['function']['arguments'] ?? '{}'), true) ?: [];
				$sql = (string) ($args['query'] ?? '');
				$step = ['purpose' => (string) ($args['purpose'] ?? ''), 'sql' => $sql];
				try {
					$rows = $this->query($sql);
					$step['rows'] = count($rows);
					$step['preview'] = array_slice($rows, 0, 20);
					$result = ['rows' => $rows, 'truncated' => count($rows) >= self::MAX_ROWS];
				} catch (\Throwable $e) {
					$step['error'] = $e->getMessage();
					$result = ['error' => $e->getMessage()];
				}
				$steps[] = $step;
				$messages[] = [
					'role' => 'tool',
					'tool_call_id' => $call['id'],
					'content' => json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR),
				];
			}
		}
		$answer ??= 'Не удалось получить ответ за отведённое число шагов.';

		$meta = [
			'model' => $model,
			'steps' => $steps,
			'usage' => $usage,
			'seconds' => round(microtime(true) - $started, 1),
		];
		$this->db->insert('assistant_messages', ['role' => 'user', 'content' => $question]);
		$id = $this->db->insert('assistant_messages', [
			'role' => 'assistant', 'content' => $answer,
			'meta' => json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR),
		]);
		return ['id' => $id, 'content' => $answer, 'meta' => $meta];
	}

	public function history(): array
	{
		$rows = $this->db->all('SELECT id, role, content, meta, created_at FROM assistant_messages ORDER BY id');
		foreach ($rows as &$r) {
			$r['meta'] = $r['meta'] ? json_decode($r['meta'], true) : null;
		}
		return $rows;
	}

	public function clear(): void
	{
		$this->db->run('DELETE FROM assistant_messages');
	}

	// ─────────────────────────── SQL ───────────────────────────

	/** Проверка запроса модели. Публичная — её покрывают тесты. */
	public static function guardSql(string $sql): string
	{
		$sql = trim($sql);
		$sql = rtrim($sql, "; \n\t");
		if ($sql === '') {
			throw new RuntimeException('Пустой запрос');
		}
		// убираем строки и комментарии, чтобы проверять только сам код запроса
		$code = preg_replace(["/'(?:[^']|'')*'/", '/"(?:[^"]|"")*"/', '/--[^\n]*/', '#/\*.*?\*/#s'], ["''", '""', ' ', ' '], $sql) ?? '';
		if (str_contains($code, ';')) {
			throw new RuntimeException('Разрешён только один запрос');
		}
		if (!preg_match('/^\s*(SELECT|WITH)\b/i', $code)) {
			throw new RuntimeException('Разрешены только запросы SELECT');
		}
		if (preg_match('/\b(INSERT|UPDATE|DELETE|DROP|ALTER|CREATE|ATTACH|DETACH|PRAGMA|VACUUM|REINDEX|ANALYZE|load_extension|readfile|writefile)\b/i', $code, $m)) {
			throw new RuntimeException("Запрещено: {$m[1]}");
		}
		foreach (self::HIDDEN_TABLES as $t) {
			if (preg_match('/\b' . preg_quote($t, '/') . '\b/i', $code)) {
				throw new RuntimeException("Таблица {$t} недоступна ассистенту");
			}
		}
		return $sql;
	}

	/** @return list<array<string, mixed>> */
	public function query(string $sql): array
	{
		$sql = self::guardSql($sql);
		$pdo = $this->readonlyConnection();
		$st = $pdo->query($sql);
		$rows = [];
		while (count($rows) < self::MAX_ROWS && ($row = $st->fetch(PDO::FETCH_ASSOC)) !== false) {
			$rows[] = $row;
		}
		$st->closeCursor();
		return $rows;
	}

	private function readonlyConnection(): PDO
	{
		$path = $this->dbPath ?? throw new RuntimeException('Не указан путь к базе');
		$pdo = new PDO('sqlite:' . $path, null, null, [
			PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
			PDO::ATTR_STRINGIFY_FETCHES => false,
			PDO::ATTR_TIMEOUT => 3,
		]);
		$pdo->exec('PRAGMA query_only = ON');
		return $pdo;
	}

	private function systemPrompt(): string
	{
		$today = date('Y-m-d');
		$company = (string) ($this->db->value("SELECT value FROM settings WHERE key = 'company_name'") ?? 'компания');
		$products = $this->db->all('SELECT id, sku, name FROM products WHERE archived = 0 ORDER BY name LIMIT 50');
		$plist = implode('; ', array_map(static fn(array $p): string => "{$p['id']} — {$p['name']} ({$p['sku']})", $products));

		return <<<TXT
		Ты — аналитик в системе управленческого учёта компании «{$company}», которая продаёт товары на Ozon и Wildberries. Отвечаешь собственнику по-русски: коротко, по делу, с цифрами. Сегодня {$today}.

		Данные бери только из базы через инструмент run_sql. Ничего не выдумывай: если данных нет — так и скажи. Перед ответом с цифрами обязательно сделай запрос.

		База SQLite. Деньги во всех таблицах — в КОПЕЙКАХ (целые числа): в ответе переводи в рубли (делить на 100) и пиши как «1 500 ₽». Даты — TEXT в формате YYYY-MM-DD.

		Таблицы:
		- products(id, sku, name, archived) — товары. Сейчас: {$plist}
		- product_listings(product_id, marketplace, external_id) — ID товара на площадках
		- marketplaces(code, name) — 'ozon', 'wb'
		- purchases(id, order_date, doc_date, product_id, qty, unit_cost, supplier) — закупки: order_date — дата заказа, doc_date — дата поступления на склад; doc_date IS NULL — товар в пути (ещё не партия, в себестоимость и остатки не входит). unit_cost — копейки за штуку
		- sales(id, sale_date, marketplace, product_id, qty, unit_price, source, external_id) — продажи, unit_price — копейки за штуку
		- returns(id, return_date, sale_id, qty) — возвраты по продажам
		- expenses(id, exp_date, marketplace, product_id, sale_id, type, amount, comment) — расходы; type: commission, logistics, advertising, storage, other
		- expense_types(code, name)
		- fifo_allocations(sale_id, lot_type, lot_id, qty, unit_cost) — списание себестоимости по FIFO: какая продажа из какой партии сколько взяла
		- return_layers(return_id, qty, unit_cost, purchase_id) — себестоимость, вернувшаяся на склад с возвратом
		- sync_runs, raw_operations — журнал загрузок из API площадок
		- audit_log(at, action, entity, details) — журнал действий

		Готовые представления — используй их, а не считай заново:
		- v_pnl_lines(op_date, product_id, marketplace, kind, subtype, ref_type, ref_id, qty, amount) — все слагаемые отчёта о прибыли: kind = 'revenue' (выручка, возвраты с минусом), 'cogs' (себестоимость по FIFO), 'expense' (расходы, subtype = тип). Прибыль = SUM(CASE WHEN kind='revenue' THEN amount ELSE -amount END). Маржинальность = прибыль / выручка.
		- v_lots(lot_type, lot_id, product_id, lot_date, qty, unit_cost) — партии; остаток партии = qty минус списания из fifo_allocations по этой партии.

		Себестоимость считается ТОЛЬКО по FIFO: каждая продажа списывает товар из самой ранней поступившей партии, где он ещё остался; партии одного дня — в порядке ввода (по id). Себестоимость продажи = SUM(qty * unit_cost) из fifo_allocations по её sale_id. Средняя закупочная цена в расчёте прибыли НЕ участвует: не подменяй ею себестоимость и не объясняй ею маржу. Если спрашивают про среднюю цену — посчитай её, но прямо скажи, что прибыль считается по FIFO, и покажи, из каких партий списаны продажи.

		Правила ответа: сначала прямой ответ, потом 2–4 пункта пояснений. Таблицу делай, только если сравниваешь несколько строк. Не показывай SQL в ответе — пользователь видит запросы отдельно.
		TXT;
	}

	// ─────────────────────────── HTTP ───────────────────────────

	private static function isReasoning(string $model): bool
	{
		return (bool) preg_match('/^(gpt-5|o\d)/', $model);
	}

	/** @return array{0:int, 1:array} */
	private static function http(string $method, string $path, string $key, ?array $payload, int $timeout): array
	{
		$ch = curl_init(self::API . $path);
		$opts = [
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_TIMEOUT => $timeout,
			CURLOPT_CONNECTTIMEOUT => 8,
			CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $key, 'Content-Type: application/json'],
		];
		if ($method === 'POST') {
			$opts[CURLOPT_POST] = true;
			$opts[CURLOPT_POSTFIELDS] = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
		}
		curl_setopt_array($ch, $opts);
		$raw = curl_exec($ch);
		if ($raw === false) {
			throw new RuntimeException(curl_error($ch) ?: 'нет соединения');
		}
		$code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
		$body = json_decode((string) $raw, true);
		return [$code, is_array($body) ? $body : []];
	}

	private static function errorText(array $body): ?string
	{
		$m = $body['error']['message'] ?? null;
		return is_string($m) ? $m : null;
	}

	private static function humanError(int $code, array $body): string
	{
		$text = self::errorText($body);
		return match (true) {
			$code === 401 => 'OpenAI не принял ключ. Проверьте его в настройках подключений',
			$code === 429 => 'OpenAI ограничил запросы: закончился баланс или превышен лимит',
			$code === 404 => 'Модель недоступна этому ключу. Выберите другую',
			$code >= 500 => 'OpenAI временно недоступен. Повторите через минуту',
			default => 'OpenAI вернул ошибку' . ($text ? ": {$text}" : " {$code}"),
		};
	}
}
