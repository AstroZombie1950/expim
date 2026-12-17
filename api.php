<?php
declare(strict_types=1);

/**
 * JSON API интерфейса. Один файл — один маршрутизатор: ?r=раздел.действие.
 *
 * Ответ всегда JSON одного вида:
 *   { ok: true,  data: … }
 *   { ok: false, error: { message, fields? } }  + HTTP-код 4xx/5xx
 * Изменяющие запросы — только POST с заголовком X-CSRF-Token.
 */

use Expim\Assistant;
use Expim\Auth;
use Expim\Connections;
use Expim\Input;
use Expim\Operations;
use Expim\Reports;
use Expim\ValidationError;
use Expim\Workspace;

require __DIR__ . '/app/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');

$base = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/') . '/';

function respond(mixed $data, int $status = 200): never
{
	http_response_code($status);
	echo json_encode(['ok' => $status < 400, 'data' => $data], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
	exit;
}

function fail(string $message, int $status = 400, array $fields = []): never
{
	http_response_code($status);
	echo json_encode(['ok' => false, 'error' => ['message' => $message, 'fields' => (object) $fields]], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
	exit;
}

try {
	$route = (string) ($_GET['r'] ?? '');
	$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
	$body = [];
	if ($method === 'POST') {
		$raw = (string) file_get_contents('php://input');
		$body = $raw === '' ? [] : json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
		if (!is_array($body)) {
			fail('Неверный формат запроса');
		}
	}

	$auth = new Auth($base);
	$auth->start();

	if ($method === 'POST' && !hash_equals($auth->csrf(), (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
		fail('Сессия устарела — обновите страницу', 419);
	}

	// ─────────────── Без входа ───────────────
	if ($route === 'auth.login' && $method === 'POST') {
		$auth->login((string) ($body['login'] ?? ''), (string) ($body['password'] ?? ''));
		session_write_close();
		respond(['redirect' => $base]);
	}
	if ($route === 'auth.reset' && $method === 'POST') {
		// Новая песочница с исходными данными. Старая остаётся на диске и удалится по сроку.
		$auth->newSandbox();
		$auth->logout();
		$auth->login(Workspace::DEMO_LOGIN, Workspace::DEMO_PASSWORD);
		respond(['redirect' => $base]);
	}

	if (!$auth->resume()) {
		fail('Войдите заново', 401);
	}
	$db = $auth->db;
	$uid = (int) $auth->user['id'];
	// Сессия больше не нужна на запись — отпускаем блокировку, чтобы долгий
	// запрос к ассистенту не держал остальные запросы этого браузера.
	if (!str_starts_with($route, 'settings.') && $route !== 'auth.logout') {
		session_write_close();
	}

	$q = new Input($_GET);
	$reports = new Reports($db);
	$period = static function () use ($q, $reports): array {
		$b = $reports->bounds();
		$from = $q->date('from', false) ?? $b['min'];
		$to = $q->date('to', false) ?? $b['max'];
		if ($from > $to) {
			[$from, $to] = [$to, $from];
		}
		return [$from, $to];
	};
	$mp = static fn(): ?string => in_array($_GET['mp'] ?? '', ['ozon', 'wb'], true) ? $_GET['mp'] : null;
	$pid = static fn(): ?int => ctype_digit((string) ($_GET['product_id'] ?? '')) ? (int) $_GET['product_id'] : null;
	$id = static fn(): int => (int) ($body['id'] ?? $_GET['id'] ?? 0) ?: fail('Не указан id');
	$ops = new Operations($db, $uid);
	$conn = new Connections($db, $uid);

	switch ("{$method} {$route}") {

		// ─────────────── Общее ───────────────
		case 'GET me':
			respond([
				'user' => $auth->publicUser(),
				'company' => $conn->setting('company_name'),
				'bounds' => $reports->bounds(),
				'products' => $db->all('SELECT id, sku, name FROM products WHERE archived = 0 ORDER BY name'),
				'marketplaces' => $db->all('SELECT code, name FROM marketplaces ORDER BY sort'),
				'expense_types' => $db->all('SELECT code, name FROM expense_types ORDER BY sort'),
				'assistant_ready' => $conn->hasKey('openai'),
			]);

		case 'POST auth.logout':
			$auth->logout();
			respond(['redirect' => $base]);

		// ─────────────── Отчёты ───────────────
		case 'GET dashboard':
			[$from, $to] = $period();
			respond($reports->dashboard($from, $to, $mp()));

		case 'GET drill':
			[$from, $to] = $period();
			$metric = (string) ($_GET['metric'] ?? '');
			$type = in_array($_GET['type'] ?? '', ['commission', 'logistics', 'advertising', 'storage', 'other'], true) ? $_GET['type'] : null;
			respond(['metric' => $metric, 'from' => $from, 'to' => $to] + $reports->drill($metric, $from, $to, $mp(), $pid(), $type));

		case 'GET stock':
			$date = $q->date('date', false) ?? $reports->bounds()['max'];
			respond($reports->stock($date));

		// ─────────────── Операции ───────────────
		case 'GET purchases':
			[$from, $to] = $period();
			respond(['from' => $from, 'to' => $to, 'rows' => $ops->purchases($from, $to, $pid())]);

		case 'POST purchases.save':
			$newId = $ops->savePurchase($body, isset($body['id']) ? (int) $body['id'] : null);
			respond(['id' => $newId]);

		case 'POST purchases.receive':
			$ops->receivePurchase($id(), $body);
			respond(['received' => true]);

		case 'POST purchases.delete':
			$ops->deletePurchase($id());
			respond(['deleted' => true]);

		case 'GET sales':
			[$from, $to] = $period();
			respond(['from' => $from, 'to' => $to, 'rows' => $ops->sales($from, $to, $mp(), $pid())]);

		case 'GET sale':
			$sale = $reports->sale($id()) ?? fail('Продажа не найдена', 404);
			$sale['expense_fields'] = $ops->saleExpenseFields((int) $sale['sale']['id']);
			respond($sale);

		case 'POST sales.preview':
			respond(['preview' => $ops->previewSale($body, isset($body['id']) && $body['id'] !== '' ? (int) $body['id'] : null)]);

		case 'POST sales.save':
			$newId = $ops->saveSale($body, isset($body['id']) ? (int) $body['id'] : null);
			respond(['id' => $newId]);

		case 'POST sales.delete':
			$ops->deleteSale($id());
			respond(['deleted' => true]);

		case 'POST returns.save':
			respond(['id' => $ops->saveReturn($body)]);

		case 'POST returns.delete':
			$ops->deleteReturn($id());
			respond(['deleted' => true]);

		case 'GET expenses':
			[$from, $to] = $period();
			$type = in_array($_GET['type'] ?? '', ['commission', 'logistics', 'advertising', 'storage', 'other'], true) ? $_GET['type'] : null;
			respond(['from' => $from, 'to' => $to, 'rows' => $ops->expenses($from, $to, $mp(), $pid(), $type)]);

		case 'POST expenses.save':
			respond(['id' => $ops->saveExpense($body, isset($body['id']) ? (int) $body['id'] : null)]);

		case 'POST expenses.delete':
			$ops->deleteExpense($id());
			respond(['deleted' => true]);

		case 'GET sales.options':
			// продажи для привязки расхода: последние, с поиском по товару
			respond($db->all(
				"SELECT s.id, s.sale_date AS date, s.marketplace, p.name AS product, s.qty, s.qty * s.unit_price AS amount
				 FROM sales s JOIN products p ON p.id = s.product_id ORDER BY s.sale_date DESC, s.id DESC LIMIT 300"));

		// ─────────────── Товары ───────────────
		case 'GET products':
			respond($ops->products());

		case 'POST products.save':
			respond(['id' => $ops->saveProduct($body, isset($body['id']) ? (int) $body['id'] : null)]);

		case 'POST products.delete':
			respond(['result' => $ops->deleteProduct($id())]);

		case 'POST products.restore':
			$ops->restoreProduct($id());
			respond(['restored' => true]);

		// ─────────────── Подключения ───────────────
		case 'GET connections':
			respond(['keys' => $conn->list()] + $conn->state());

		case 'POST connections.save':
			$provider = (string) ($body['provider'] ?? '');
			$check = $conn->save($provider, (string) ($body['client_id'] ?? ''), (string) ($body['secret'] ?? ''));
			respond($check);

		case 'POST connections.delete':
			$conn->delete((string) ($body['provider'] ?? ''));
			respond(['deleted' => true]);

		case 'GET connections.sample':
			respond(Connections::sample((string) ($_GET['provider'] ?? '')));

		case 'POST sync.run':
			$which = (string) ($body['marketplace'] ?? 'all');
			$out = [];
			foreach ($which === 'all' ? ['ozon', 'wb'] : [$which] as $m) {
				if (!in_array($m, ['ozon', 'wb'], true)) {
					fail('Неизвестная площадка');
				}
				$out[$m] = $conn->sync($m);
			}
			respond($out);

		case 'POST sync.simulate':
			$conn->simulateRetro();
			respond(['ok' => true]);

		// ─────────────── Ассистент ───────────────
		case 'GET assistant':
			$key = $db->one("SELECT status, details FROM api_credentials WHERE provider = 'openai'");
			$details = $key ? (json_decode((string) $key['details'], true) ?: []) : [];
			respond([
				'ready' => $conn->hasKey('openai'),
				'model' => $conn->setting('assistant_model'),
				'models' => $details['models'] ?? [],
				'messages' => (new Assistant($db))->history(),
			]);

		case 'POST assistant.ask':
			$key = $conn->secret('openai') ?? fail('Подключите ключ OpenAI в настройках', 409);
			$model = $conn->setting('assistant_model') ?? 'gpt-5.4-mini';
			set_time_limit(300);
			respond((new Assistant($db, Workspace::path($auth->ws)))->ask((string) ($body['question'] ?? ''), $key, $model));

		case 'POST assistant.model':
			$key = $db->one("SELECT details FROM api_credentials WHERE provider = 'openai'");
			$models = $key ? (json_decode((string) $key['details'], true)['models'] ?? []) : [];
			$model = (string) ($body['model'] ?? '');
			if (!in_array($model, $models, true)) {
				fail('Модель недоступна этому ключу', 422);
			}
			$conn->setSetting('assistant_model', $model);
			respond(['model' => $model]);

		case 'POST assistant.clear':
			(new Assistant($db))->clear();
			respond(['cleared' => true]);

		// ─────────────── Настройки ───────────────
		case 'POST settings.profile':
			$in = new Input($body);
			$name = $in->str('name', 80, true, 'Имя');
			$email = $in->str('email', 120, false, 'Почта');
			$position = $in->str('position', 80, false, 'Должность');
			$color = $in->in('avatar_color', ['indigo', 'teal', 'amber', 'rose', 'violet', 'slate'], true);
			if ($email !== null && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
				$in->fail('email', 'Почта в формате name@example.com');
			}
			$in->check();
			$db->run('UPDATE users SET name = ?, email = ?, position = ?, avatar_color = ? WHERE id = ?', [$name, $email, $position, $color, $uid]);
			$ops->audit('settings.profile', 'user', $uid, null);
			$auth->resume();
			respond(['user' => $auth->publicUser()]);

		case 'POST settings.prefs':
			$in = new Input($body);
			$theme = $in->in('theme', ['light', 'dark', 'system'], true);
			$periodPref = $in->in('default_period', ['all', 'month', 'last_month', '30d', '90d', 'year'], true);
			$in->check();
			$db->run('UPDATE users SET theme = ?, default_period = ? WHERE id = ?', [$theme, $periodPref, $uid]);
			$auth->resume();
			respond(['user' => $auth->publicUser()]);

		case 'POST settings.company':
			$in = new Input($body);
			$company = $in->str('company_name', 80, true, 'Название');
			$in->check();
			$conn->setSetting('company_name', $company);
			$ops->audit('settings.company', null, null, $company);
			respond(['company' => $company]);

		case 'POST settings.password':
			$auth->changePassword((string) ($body['current'] ?? ''), (string) ($body['new'] ?? ''), (string) ($body['confirm'] ?? ''));
			respond(['changed' => true]);

		case 'GET audit':
			respond($db->all(
				'SELECT a.at, a.action, a.entity, a.entity_id, a.details, u.name AS user
				 FROM audit_log a LEFT JOIN users u ON u.id = a.user_id ORDER BY a.id DESC LIMIT 50'));
	}

	fail('Неизвестный запрос', 404);
} catch (ValidationError $e) {
	fail($e->getMessage(), $e->status, $e->fields);
} catch (JsonException) {
	fail('Неверный формат запроса');
} catch (Throwable $e) {
	error_log('[expim api] ' . $e::class . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
	fail('Внутренняя ошибка. Попробуйте ещё раз — если повторится, сбросьте демо', 500);
}
