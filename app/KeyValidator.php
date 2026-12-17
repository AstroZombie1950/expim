<?php
declare(strict_types=1);

namespace Expim;

/**
 * Проверка ключей доступа к API.
 *
 * К площадкам в прототипе запросы не уходят, поэтому их ключи проверяются
 * офлайн — но по-настоящему, насколько это возможно без запроса:
 *   - Ozon Seller: Client-Id — число, Api-Key — UUID;
 *   - Ozon Performance: Client ID вида «…@advertising.performance.ozon.ru» и секрет;
 *   - WB: токен — JWT. Его можно разобрать без запроса: срок действия,
 *     категории прав, признак «только чтение» и тестового контура.
 *     Подпись проверяет только сам WB, об этом честно говорим.
 * Ключ OpenAI проверяется живым запросом: ассистент им реально пользуется.
 *
 * Ответ: status = valid | warning | invalid, message — главное одной фразой,
 * notes — подробности списком, details — то, что сохраняем вместе с ключом.
 */
final class KeyValidator
{
	/**
	 * Категории токена WB — номера битов поля «s».
	 * Источник: openapi.wb.ru, раздел «Авторизация». Бит категории «Финансы»
	 * в официальной таблице не описан — не придумываем его (docs/AI-LOG.md, №3).
	 */
	public const WB_SCOPES = [
		1 => 'Контент',
		2 => 'Аналитика',
		3 => 'Цены и скидки',
		4 => 'Маркетплейс',
		5 => 'Статистика',
		6 => 'Продвижение',
		7 => 'Вопросы и отзывы',
		8 => 'Рекомендации',
		9 => 'Чат с покупателями',
		10 => 'Поставки',
		11 => 'Возвраты покупателями',
		12 => 'Документы',
	];
	public const WB_READONLY_BIT = 30;

	/** Что нужно модулю аналитики от токена WB и зачем. */
	private const WB_NEEDED = [
		5 => 'продажи и отчёт о реализации',
		6 => 'расходы на рекламу',
	];

	public static function ozonSeller(string $clientId, string $apiKey): array
	{
		$clientId = trim($clientId);
		$apiKey = trim($apiKey);
		$errors = [];
		if ($clientId === '') {
			$errors['client_id'] = 'Укажите Client ID';
		} elseif (!preg_match('/^\d{1,12}$/', $clientId)) {
			$errors['client_id'] = 'Client ID у Ozon — только цифры, например 123456';
		}
		if ($apiKey === '') {
			$errors['secret'] = 'Вставьте API-ключ';
		} elseif (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $apiKey)) {
			$errors['secret'] = 'API-ключ Ozon выглядит как 8-4-4-4-12 символов через дефис (UUID)';
		}
		if ($errors) {
			return ['status' => 'invalid', 'message' => 'Ключ не принят: неверный формат', 'fields' => $errors, 'notes' => [], 'details' => []];
		}
		return [
			'status' => 'valid',
			'message' => 'Ключ принят: формат верный',
			'notes' => [
				'Client ID и API-ключ соответствуют формату Ozon Seller API',
				'Права ключа Ozon сообщает только в ответ на запрос — проверим при первой синхронизации',
				'В демо-версии запросы к Ozon не отправляются: данные берутся из тестового контура',
			],
			'details' => [],
		];
	}

	public static function ozonPerformance(string $clientId, string $secret): array
	{
		$clientId = trim($clientId);
		$secret = trim($secret);
		$errors = [];
		if ($clientId === '') {
			$errors['client_id'] = 'Укажите Client ID';
		} elseif (!preg_match('/^[\w.\-]+@advertising\.performance\.ozon\.ru$/', $clientId)) {
			$errors['client_id'] = 'Client ID рекламного кабинета заканчивается на @advertising.performance.ozon.ru';
		}
		if ($secret === '') {
			$errors['secret'] = 'Вставьте Client Secret';
		} elseif (!preg_match('/^[A-Za-z0-9_\-]{20,200}$/', $secret)) {
			$errors['secret'] = 'Client Secret — строка из латиницы, цифр, «-» и «_», не короче 20 символов';
		}
		if ($errors) {
			return ['status' => 'invalid', 'message' => 'Ключ не принят: неверный формат', 'fields' => $errors, 'notes' => [], 'details' => []];
		}
		return [
			'status' => 'valid',
			'message' => 'Ключ принят: формат верный',
			'notes' => [
				'Нужен для расходов на рекламу: Seller API их не отдаёт',
				'Токен доступа по этой паре выдаёт Ozon (живёт 30 минут), система будет обновлять его сама',
				'В демо-версии запросы к Ozon не отправляются',
			],
			'details' => [],
		];
	}

	public static function wb(string $token, ?int $now = null): array
	{
		$now ??= time();
		$token = trim(preg_replace('/^Bearer\s+/i', '', trim($token)) ?? '');
		$bad = static fn(string $msg): array => [
			'status' => 'invalid', 'message' => 'Ключ не принят: ' . $msg,
			'fields' => ['secret' => $msg], 'notes' => [], 'details' => [],
		];

		if ($token === '') {
			return $bad('вставьте токен');
		}
		$parts = explode('.', $token);
		if (count($parts) !== 3 || in_array('', $parts, true)) {
			return $bad('токен WB состоит из трёх частей через точку (формат JWT)');
		}
		$header = json_decode(self::b64url($parts[0]) ?? '', true);
		$payload = json_decode(self::b64url($parts[1]) ?? '', true);
		if (!is_array($header) || !is_array($payload)) {
			return $bad('части токена не читаются — скопируйте его целиком, без пробелов');
		}

		$notes = [];
		$warnings = [];

		if (($header['alg'] ?? '') !== 'ES256') {
			$warnings[] = 'Алгоритм подписи «' . ($header['alg'] ?? '—') . '», у токенов WB — ES256. Проверьте, что это токен из кабинета WB';
		}

		$exp = isset($payload['exp']) && is_numeric($payload['exp']) ? (int) $payload['exp'] : null;
		if ($exp === null) {
			$warnings[] = 'В токене нет срока действия (exp)';
		} elseif ($exp <= $now) {
			return $bad('срок действия токена истёк ' . date('d.m.Y', $exp) . '. Создайте новый в кабинете WB');
		} else {
			$days = intdiv($exp - $now, 86400);
			$notes[] = 'Действует до ' . date('d.m.Y', $exp) . " ({$days} дн.)";
			if ($days < 14) {
				$warnings[] = "Токен истекает через {$days} дн. — заранее выпустите новый";
			}
		}

		$s = isset($payload['s']) && is_numeric($payload['s']) ? (int) $payload['s'] : 0;
		$scopes = [];
		$unknown = [];
		for ($bit = 0; $bit < 31; $bit++) {
			if (!($s & (1 << $bit)) || $bit === self::WB_READONLY_BIT) {
				continue;
			}
			isset(self::WB_SCOPES[$bit]) ? $scopes[] = self::WB_SCOPES[$bit] : $unknown[] = $bit;
		}
		$readonly = (bool) ($s & (1 << self::WB_READONLY_BIT));

		if ($scopes) {
			$notes[] = 'Категории: ' . implode(', ', $scopes);
		}
		if ($unknown) {
			$notes[] = 'Прочие права: биты ' . implode(', ', $unknown) . ' (в официальной таблице WB не описаны)';
		}
		$notes[] = $readonly ? 'Только чтение — для аналитики этого достаточно' : 'Токен с правом записи — для аналитики хватило бы «только чтение»';

		foreach (self::WB_NEEDED as $bit => $why) {
			if (!($s & (1 << $bit))) {
				$warnings[] = 'Нет категории «' . self::WB_SCOPES[$bit] . "» — не загрузятся {$why}";
			}
		}
		$test = !empty($payload['t']);
		if ($test) {
			$warnings[] = 'Это токен тестового контура WB: настоящих продаж по нему не будет';
		}
		$notes[] = 'Подпись токена проверяет только WB — при первом запросе';

		return [
			'status' => $warnings ? 'warning' : 'valid',
			'message' => $warnings ? 'Ключ принят с замечаниями' : 'Ключ принят: срок и права в порядке',
			'notes' => array_merge($warnings, $notes),
			'warnings' => $warnings,
			'details' => ['exp' => $exp, 'scopes' => $scopes, 'readonly' => $readonly, 'test' => $test],
		];
	}

	/** Формат ключа OpenAI. Живую проверку делает Assistant::checkKey(). */
	public static function openaiFormat(string $key): ?string
	{
		$key = trim($key);
		if ($key === '') {
			return 'Вставьте API-ключ OpenAI';
		}
		if (!preg_match('/^sk-[A-Za-z0-9_\-]{20,300}$/', $key)) {
			return 'Ключ OpenAI начинается с «sk-» и состоит из латиницы, цифр, «-» и «_»';
		}
		return null;
	}

	/** Пример токена WB для демо: структура настоящая, подпись — заглушка. */
	public static function sampleWbToken(?int $now = null): string
	{
		$now ??= time();
		$enc = static fn(array $a): string => rtrim(strtr(base64_encode(json_encode($a)), '+/', '-_'), '=');
		$uuid = static fn(): string => vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex(random_bytes(16)), 4));
		$header = ['alg' => 'ES256', 'kid' => '20261201v1', 'typ' => 'JWT'];
		$payload = [
			'ent' => 1,
			'exp' => $now + 180 * 86400,
			'id' => $uuid(),
			'iid' => random_int(10_000_000, 99_999_999),
			'oid' => random_int(1_000_000, 9_999_999),
			's' => (1 << 5) | (1 << 6) | (1 << self::WB_READONLY_BIT),
			'sid' => $uuid(),
			't' => false,
			'uid' => random_int(10_000_000, 99_999_999),
		];
		$sig = rtrim(strtr(base64_encode(random_bytes(64)), '+/', '-_'), '=');
		return $enc($header) . '.' . $enc($payload) . '.' . $sig;
	}

	public static function sampleOzon(): array
	{
		return [
			'client_id' => (string) random_int(100_000, 3_999_999),
			'secret' => vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex(random_bytes(16)), 4)),
		];
	}

	public static function sampleOzonPerformance(): array
	{
		return [
			'client_id' => random_int(10_000_000, 99_999_999) . '-' . (time() * 1000 + random_int(0, 999)) . '@advertising.performance.ozon.ru',
			'secret' => rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '='),
		];
	}

	private static function b64url(string $s): ?string
	{
		$d = base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4), true);
		return $d === false ? null : $d;
	}
}
