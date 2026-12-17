<?php
/**
 * Автотесты прототипа. Без зависимостей: php tests/run.php
 *
 * Каждый тест собирает свою базу с нуля во временной папке — тесты
 * не зависят друг от друга и не трогают песочницы гостей.
 * Любое предупреждение PHP (в том числе Deprecated) роняет тест:
 * bootstrap превращает их в исключения.
 */
declare(strict_types=1);

require __DIR__ . '/../app/bootstrap.php';

use Expim\{Assistant, Connections, Db, Fifo, Inventory, KeyValidator, Operations, Reports, ValidationError, Workspace};

const TMP = __DIR__ . '/_tmp';
const FROM = '2026-12-01';
const TO = '2026-12-31';

$tests = [];
$test = static function (string $name, callable $fn) use (&$tests): void { $tests[$name] = $fn; };

final class Fail extends RuntimeException {}

function eq(mixed $expected, mixed $actual, string $what): void
{
	if ($expected !== $actual) {
		throw new Fail("{$what}: ожидали " . var_export($expected, true) . ', получили ' . var_export($actual, true));
	}
}

function ok(bool $cond, string $what): void
{
	if (!$cond) {
		throw new Fail($what);
	}
}

function throws(callable $fn, string $class, string $what): Throwable
{
	try {
		$fn();
	} catch (Throwable $e) {
		if ($e instanceof $class) {
			return $e;
		}
		throw new Fail("{$what}: ожидали {$class}, получили " . $e::class . ': ' . $e->getMessage());
	}
	throw new Fail("{$what}: исключения не было");
}

/** Свежая база с данными тестового задания (как у нового гостя). */
function demo(): array
{
	static $n = 0;
	is_dir(TMP) || mkdir(TMP, 0700, true);
	$path = TMP . '/t' . getmypid() . '-' . (++$n) . '.sqlite';
	@unlink($path);
	$db = Workspace::build($path);
	return [$db, $path];
}

function kpi(Db $db, ?string $mp = null): array
{
	return (new Reports($db))->dashboard(FROM, TO, $mp)['kpi'];
}

function product(Db $db, string $sku): int
{
	return (int) $db->value('SELECT id FROM products WHERE sku = ?', [$sku]);
}

// ═══════════════════════════ Отчёт на данных задания ═══════════════════════════

$test('Итоги задания: выручка 6900, себестоимость 4000, расходы 1290, прибыль 1610, маржа 23,3%', function (): void {
	[$db] = demo();
	$k = kpi($db);
	eq(690000, $k['revenue'], 'выручка, коп.');
	eq(400000, $k['cogs'], 'себестоимость');
	eq(69000, $k['commission'], 'комиссия');
	eq(27000, $k['logistics'], 'логистика');
	eq(33000, $k['advertising'], 'реклама');
	eq(129000, $k['expenses'], 'расходы');
	eq(161000, $k['profit'], 'прибыль');
	eq(23.3, $k['margin'], 'маржа');
	eq(5, $k['qty_sold'], 'продано штук');
});

$test('Разрез по товарам и площадкам совпадает с ручным расчётом', function (): void {
	[$db] = demo();
	$d = (new Reports($db))->dashboard(FROM, TO, null);
	$by = array_column($d['products'], null, 'sku');
	eq(450000, $by['A-001']['revenue'], 'А: выручка');
	eq(85000, $by['A-001']['profit'], 'А: прибыль');
	eq(18.9, $by['A-001']['margin'], 'А: маржа');
	eq(240000, $by['B-001']['revenue'], 'Б: выручка');
	eq(76000, $by['B-001']['profit'], 'Б: прибыль');

	$oz = kpi($db, 'ozon');
	$wb = kpi($db, 'wb');
	eq(540000, $oz['revenue'], 'Ozon: выручка');
	eq(141000, $oz['profit'], 'Ozon: прибыль');
	eq(150000, $wb['revenue'], 'WB: выручка');
	eq(20000, $wb['profit'], 'WB: прибыль');
	eq($oz['profit'] + $wb['profit'], kpi($db)['profit'], 'сумма площадок = итог');
});

$test('FIFO: Товар А по Ozon списан 800 + 1000, по WB — 1000', function (): void {
	[$db] = demo();
	$cogs = $db->all(
		"SELECT s.marketplace, SUM(a.qty * a.unit_cost) AS c, GROUP_CONCAT(a.unit_cost) AS costs
		 FROM fifo_allocations a JOIN sales s ON s.id = a.sale_id
		 WHERE s.product_id = ? GROUP BY s.marketplace ORDER BY s.marketplace", [product($db, 'A-001')]);
	eq(['ozon', 180000, '80000,100000'], [$cogs[0]['marketplace'], (int) $cogs[0]['c'], $cogs[0]['costs']], 'Ozon');
	eq(['wb', 100000], [$cogs[1]['marketplace'], (int) $cogs[1]['c']], 'WB');
});

$test('Остаток на складе: А — 1 шт. по 1000, Б — 3 шт. по 600, всего 2800', function (): void {
	[$db] = demo();
	$st = (new Reports($db))->stock('2026-12-31');
	eq(280000, $st['value'], 'стоимость остатка');
	eq(4, $st['qty'], 'штук');
	$by = array_column($st['products'], null, 'sku');
	eq([1, 100000], [$by['A-001']['qty'], $by['A-001']['value']], 'Товар А');
	eq([3, 180000], [$by['B-001']['qty'], $by['B-001']['value']], 'Товар Б');
	// на дату до первой продажи — всё, что закупили: А 1 + 3, Б 5
	eq(9, (new Reports($db))->stock('2026-12-04')['qty'], 'остаток на 04.12');
});

$test('Расшифровка любой цифры сходится с самой цифрой', function (): void {
	[$db] = demo();
	$r = new Reports($db);
	$k = kpi($db);
	eq($k['revenue'], array_sum(array_column($r->drill('revenue', FROM, TO, null, null, null)['lines'], 'amount')), 'выручка');
	eq($k['cogs'], array_sum(array_column($r->drill('cogs', FROM, TO, null, null, null)['lines'], 'amount')), 'себестоимость');
	eq($k['expenses'], array_sum(array_column($r->drill('expenses', FROM, TO, null, null, null)['lines'], 'amount')), 'расходы');
	eq($k['profit'], array_sum(array_column($r->drill('profit', FROM, TO, null, null, null)['sales'], 'profit')), 'прибыль');
});

// ═══════════════════════════ FIFO: пересчёт и защита ═══════════════════════════

$test('Поступление задним числом меняет себестоимость уже проведённых продаж', function (): void {
	[$db] = demo();
	$ops = new Operations($db);
	// партия 30.11 (2 × 500) встаёт в очередь первой. Было по А: Ozon 800 + 1000, WB 1000 = 2800.
	// Стало: Ozon 500 + 500, WB 800 = 1800 — каждая продажа сдвинулась на партию раньше
	$ops->savePurchase(['date' => '2026-11-30', 'product_id' => product($db, 'A-001'), 'qty' => 2, 'unit_cost' => '500']);
	$k = kpi($db);
	eq(400000 - 280000 + 180000, $k['cogs'], 'себестоимость после пересчёта');
	eq(161000 + 100000, $k['profit'], 'прибыль выросла на 1000');
	eq(690000, $k['revenue'], 'выручка не изменилась');
});

$test('Продать больше остатка нельзя — с понятным сообщением', function (): void {
	[$db] = demo();
	$e = throws(fn() => (new Operations($db))->saveSale([
		'date' => '2026-12-08', 'marketplace' => 'wb', 'product_id' => product($db, 'A-001'), 'qty' => 2, 'unit_price' => '1500',
	]), ValidationError::class, 'перепродажа');
	ok(str_contains($e->getMessage(), 'свободно только 1 шт.'), 'текст ошибки: ' . $e->getMessage());
	eq(3, (int) $db->value('SELECT COUNT(*) FROM sales'), 'продажа не сохранилась');
});

$test('Поступление нельзя удалить, если без него продажам не хватит товара', function (): void {
	[$db] = demo();
	$ops = new Operations($db);
	// Б: единственная партия, из неё уже продали 2 шт.
	$b = (int) $db->value("SELECT id FROM purchases WHERE doc_date = '2026-12-04'");
	throws(fn() => $ops->deletePurchase($b), ValidationError::class, 'удаление партии Б');
	// А: без партии 01.12 (1 × 800) три продажи всё равно покрывает партия 03.12 (3 × 1000) —
	// удалить можно, себестоимость пересчитается: 800 + 1000 + 1000 → 3 × 1000
	$a = (int) $db->value("SELECT id FROM purchases WHERE doc_date = '2026-12-01'");
	$ops->deletePurchase($a);
	eq(400000 + 20000, kpi($db)['cogs'], 'себестоимость после удаления партии А');
});

$test('Закупка в пути не влияет на расчёт, пока её не примут; приёмка ставит партию в FIFO', function (): void {
	[$db] = demo();
	$ops = new Operations($db);
	$r = new Reports($db);
	$a = product($db, 'A-001');
	// в демо-данных: А, 5 × 1050, заказ 12.12, ещё не поступила
	$t = (int) $db->value('SELECT id FROM purchases WHERE doc_date IS NULL');
	eq(400000, kpi($db)['cogs'], 'себестоимость задания не изменилась');
	$st = $r->stock(TO);
	eq([4, 280000], [$st['qty'], $st['value']], 'в остатке товара в пути нет');
	eq([5, 525000], [$st['transit']['qty'], $st['transit']['value']], 'в пути — отдельной строкой');
	eq(0, $r->stock('2026-12-11')['transit']['qty'], 'до заказа в пути ничего');

	// продать из «пути» нельзя; расчёт до сохранения показывает, чего не хватит
	$sale = ['date' => '2026-12-20', 'marketplace' => 'wb', 'product_id' => $a, 'qty' => 2, 'unit_price' => '1500'];
	$e = throws(fn() => $ops->saveSale($sale), ValidationError::class, 'продажа из пути');
	ok(str_contains($e->getMessage(), 'примите закупку в пути (5 шт.)'), 'подсказка про закупку в пути: ' . $e->getMessage());
	$p = $ops->previewSale($sale);
	eq([1, 100000, 5], [$p['uncovered'], $p['cogs'], $p['transit_qty']], 'расчёт: 1 шт. из партии 03.12, второй нет');

	throws(fn() => $ops->receivePurchase($t, ['date' => '2026-12-10']), ValidationError::class, 'поступление раньше заказа');
	$ops->receivePurchase($t, ['date' => '2026-12-15']);
	throws(fn() => $ops->receivePurchase($t, ['date' => '2026-12-16']), ValidationError::class, 'повторная приёмка');
	$st = $r->stock(TO);
	eq([9, 805000, 0], [$st['qty'], $st['value'], $st['transit']['qty']], 'после приёмки — в остатке');
	eq(5, $r->stock('2026-12-14')['transit']['qty'], 'на 14.12 товар ещё был в пути');

	// теперь та же продажа проходит: 1 × 1000 (партия 03.12) + 1 × 1050 (принятая 15.12)
	$p = $ops->previewSale($sale);
	eq([0, 205000, 2], [$p['uncovered'], $p['cogs'], count($p['lots'])], 'расчёт после приёмки');
	$id = $ops->saveSale($sale);
	eq(205000, (int) $db->value('SELECT SUM(qty * unit_cost) FROM fifo_allocations WHERE sale_id = ?', [$id]), 'сохранили то же, что показали');
});

$test('Возврат встаёт на склад по себестоимости проданной партии', function (): void {
	[$db] = demo();
	$ops = new Operations($db);
	$saleId = (int) $db->value("SELECT id FROM sales WHERE marketplace = 'ozon' AND sale_date = '2026-12-05'");
	$ops->saveReturn(['sale_id' => $saleId, 'date' => '2026-12-09', 'qty' => 1]);
	$st = (new Reports($db))->stock('2026-12-31');
	$a = array_column($st['products'], null, 'sku')['A-001'];
	eq(2, $a['qty'], 'на складе А после возврата');
	// возвращается последняя списанная единица — из партии по 1000
	eq(200000, $a['value'], 'стоимость А');
	eq(690000 - 150000, kpi($db)['revenue'], 'выручка уменьшилась на возврат');
});

$test('Чистый движок: продажа без партии не теряется, а помечается непокрытой', function (): void {
	$r = Fifo::run(
		[['id' => 1, 'date' => '2026-12-02', 'qty' => 1, 'unit_cost' => 100]],
		[['id' => 1, 'date' => '2026-12-01', 'qty' => 1], ['id' => 2, 'date' => '2026-12-02', 'qty' => 1]],
		[],
	);
	eq([1 => 1], $r['uncovered'], 'непокрытая продажа');
	eq('purchase', $r['allocations'][1]['lot_type'], 'вторая продажа взяла партию того же дня');
});

// ═══════════════════════════ Интеграция ═══════════════════════════

$test('Повторная загрузка ничего не дублирует, перерасчёт площадки подхватывается', function (): void {
	[$db] = demo();
	$c = new Connections($db);
	$before = kpi($db);

	$again = $c->sync('ozon')['ozon'] ?? $c->sync('ozon');
	eq(0, $again['new'], 'новых операций при повторе');
	eq(0, $again['changed'], 'изменённых при повторе');
	eq($before, kpi($db), 'отчёт не изменился');

	$c->simulateRetro();
	$oz = $c->sync('ozon');
	$oz = $oz['ozon'] ?? $oz;
	eq(1, $oz['changed'], 'Ozon: изменилась одна операция');
	ok($oz['reconcile']['ok'], 'Ozon: сверка с итогами сошлась');
	$wb = $c->sync('wb');
	$wb = $wb['wb'] ?? $wb;
	eq(1, $wb['new'], 'WB: пришла коррекция логистики');
	ok($wb['reconcile']['ok'], 'WB: сверка сошлась');

	$after = kpi($db);
	eq($before['commission'] + 3000, $after['commission'], 'комиссия Ozon +30 ₽');
	eq($before['logistics'] + 2000, $after['logistics'], 'логистика WB +20 ₽');
	eq($before['profit'] - 5000, $after['profit'], 'прибыль −50 ₽');
});

$test('Операцию из API нельзя удалить руками', function (): void {
	[$db] = demo();
	$id = (int) $db->value("SELECT id FROM sales WHERE source = 'ozon' LIMIT 1");
	$e = throws(fn() => (new Operations($db))->deleteSale($id), ValidationError::class, 'удаление продажи из API');
	eq(409, $e->status, 'код ответа');
});

// ═══════════════════════════ Ключи ═══════════════════════════

$test('Ключ Ozon: числовой Client ID и UUID', function (): void {
	eq('valid', KeyValidator::ozonSeller('123456', '0a39f1c2-5b7e-4d21-9a8f-3c2b1e0dc80e')['status'], 'верный ключ');
	eq('invalid', KeyValidator::ozonSeller('12a', '0a39f1c2-5b7e-4d21-9a8f-3c2b1e0dc80e')['status'], 'буквы в Client ID');
	eq('invalid', KeyValidator::ozonSeller('123456', 'not-a-uuid')['status'], 'не UUID');
	$s = KeyValidator::sampleOzon();
	eq('valid', KeyValidator::ozonSeller($s['client_id'], $s['secret'])['status'], 'демо-ключ проходит свою проверку');
});

$test('Токен WB: срок действия и категории читаются из JWT', function (): void {
	$now = strtotime('2026-12-17 12:00:00 UTC');
	$ok = KeyValidator::wb(KeyValidator::sampleWbToken($now), $now);
	ok(in_array($ok['status'], ['valid', 'warning'], true), 'демо-токен принят: ' . $ok['message']);
	$expired = KeyValidator::wb(KeyValidator::sampleWbToken($now), $now + 400 * 86400);
	eq('invalid', $expired['status'], 'просроченный токен');
	eq('invalid', KeyValidator::wb('abc.def', $now)['status'], 'не JWT');
	// токен без категорий «Статистика» и «Продвижение»
	$b64 = static fn(array $a): string => rtrim(strtr(base64_encode(json_encode($a)), '+/', '-_'), '=');
	$noScopes = $b64(['alg' => 'ES256', 'typ' => 'JWT']) . '.' . $b64(['exp' => $now + 86400, 's' => 1 << 1, 'sid' => 'x']) . '.c2ln';
	$r = KeyValidator::wb($noScopes, $now);
	ok($r['status'] !== 'valid', 'без нужных категорий ключ не «зелёный»');
});

// ═══════════════════════════ Ассистент ═══════════════════════════

$test('SQL ассистента: только один SELECT, служебные таблицы закрыты', function (): void {
	Assistant::guardSql('SELECT * FROM v_pnl_lines');
	Assistant::guardSql("WITH x AS (SELECT 1) SELECT REPLACE('a;b', ';', ',') FROM x;");
	$bad = [
		'DELETE FROM sales', 'SELECT 1; DROP TABLE sales', 'PRAGMA table_info(users)',
		'SELECT password_hash FROM users', 'SELECT * FROM api_credentials',
		"ATTACH DATABASE 'x' AS y", 'SELECT * FROM sqlite_master', 'UPDATE sales SET qty = 0',
	];
	foreach ($bad as $sql) {
		throws(fn() => Assistant::guardSql($sql), RuntimeException::class, $sql);
	}
});

$test('Даже пропущенная запись упрётся в соединение «только чтение»', function (): void {
	[$db, $path] = demo();
	$a = new Assistant($db, $path);
	eq(3, (int) $a->query('SELECT COUNT(*) AS n FROM sales')[0]['n'], 'чтение работает');
	// обходим guardSql и пишем напрямую в readonly-соединение
	$m = new ReflectionMethod(Assistant::class, 'readonlyConnection');
	$pdo = $m->invoke($a);
	throws(fn() => $pdo->exec('DELETE FROM sales'), PDOException::class, 'запись в readonly');
});

// ═══════════════════════════ Запуск ═══════════════════════════

$only = $argv[1] ?? null;
$passed = $failed = 0;
$t0 = microtime(true);
foreach ($tests as $name => $fn) {
	if ($only !== null && !str_contains(mb_strtolower($name), mb_strtolower($only))) {
		continue;
	}
	try {
		$fn();
		$passed++;
		echo "  \033[32m✓\033[0m {$name}\n";
	} catch (Throwable $e) {
		$failed++;
		$where = $e instanceof Fail ? '' : ' (' . $e::class . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . ')';
		echo "  \033[31m✗\033[0m {$name}\n      {$e->getMessage()}{$where}\n";
	}
}
array_map('unlink', glob(TMP . '/*') ?: []);
@rmdir(TMP);
printf("\n%d прошло, %d упало · %.1f с\n", $passed, $failed, microtime(true) - $t0);
exit($failed ? 1 : 0);
