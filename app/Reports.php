<?php
declare(strict_types=1);

namespace Expim;

/**
 * Отчёты. Все цифры считаются из представления v_pnl_lines (sql/schema.sql):
 * сводка — его суммы, расшифровка — его строки с теми же фильтрами.
 * Поэтому расшифровка любой цифры всегда сходится с самой цифрой.
 */
final class Reports
{
	private const EXPENSE_TYPES = ['commission' => 'Комиссия', 'logistics' => 'Логистика', 'advertising' => 'Реклама', 'other' => 'Прочее'];

	public function __construct(private readonly Db $db)
	{
	}

	/** Границы «всего периода»: от первой операции до сегодня (или последней операции, если она позже). */
	public function bounds(): array
	{
		$min = $this->db->value('SELECT MIN(d) FROM (
			SELECT MIN(doc_date) d FROM purchases UNION ALL SELECT MIN(sale_date) FROM sales
			UNION ALL SELECT MIN(exp_date) FROM expenses UNION ALL SELECT MIN(return_date) FROM returns)');
		$max = $this->db->value('SELECT MAX(d) FROM (
			SELECT MAX(doc_date) d FROM purchases UNION ALL SELECT MAX(sale_date) FROM sales
			UNION ALL SELECT MAX(exp_date) FROM expenses UNION ALL SELECT MAX(return_date) FROM returns)');
		$today = date('Y-m-d');
		return ['min' => $min ?? $today, 'max' => max((string) ($max ?? $today), $today), 'today' => $today];
	}

	/** Строки отчёта «товар × площадка» — sql/report_pnl.sql. */
	public function pnlRows(string $from, string $to, ?string $mp): array
	{
		static $sql = null;
		$sql ??= (string) file_get_contents(EXPIM_ROOT . '/sql/report_pnl.sql');
		$rows = $this->db->all($sql, ['from' => $from, 'to' => $to, 'mp' => $mp]);
		foreach ($rows as &$r) {
			foreach (['product_id', 'qty_sold', 'qty_returned', 'revenue', 'cogs', 'commission', 'logistics', 'advertising', 'other_expenses', 'expenses', 'profit', 'qty_uncovered'] as $k) {
				$r[$k] = $r[$k] === null ? null : (int) $r[$k];
			}
		}
		return $rows;
	}

	public function dashboard(string $from, string $to, ?string $mp): array
	{
		$rows = $this->pnlRows($from, $to, $mp);
		$total = self::sum($rows);
		// Остаток — на конец периода, но не в будущем: на 31.12 при «этом месяце» он ещё не известен
		$stock = $this->stock(min($to, date('Y-m-d')));

		// по товарам
		$byProduct = [];
		foreach ($rows as $r) {
			$key = $r['product_id'] ?? 0;
			$byProduct[$key] ??= ['product_id' => $r['product_id'], 'name' => $r['product_name'], 'sku' => $r['product_sku'], 'rows' => []];
			$byProduct[$key]['rows'][] = $r;
		}
		$stockByProduct = [];
		foreach ($stock['products'] as $sp) {
			$stockByProduct[$sp['product_id']] = $sp;
		}
		// товары без продаж за период тоже показываем, если у них есть остаток
		foreach ($stockByProduct as $pid => $sp) {
			$byProduct[$pid] ??= ['product_id' => $pid, 'name' => $sp['name'], 'sku' => $sp['sku'], 'rows' => []];
		}
		$products = [];
		foreach ($byProduct as $p) {
			$s = self::sum($p['rows']);
			$st = $p['product_id'] !== null ? ($stockByProduct[$p['product_id']] ?? null) : null;
			$products[] = ['product_id' => $p['product_id'], 'name' => $p['name'], 'sku' => $p['sku']] + $s + [
				'stock_qty' => $st['qty'] ?? 0,
				'stock_value' => $st['value'] ?? 0,
				'by_marketplace' => array_map(static fn(array $r): array => ['marketplace' => $r['marketplace']] + self::sum([$r]), $p['rows']),
			];
		}
		usort($products, static fn(array $a, array $b): int => [$b['profit'], $b['revenue']] <=> [$a['profit'], $a['revenue']]);

		// по площадкам
		$byMp = [];
		foreach ($rows as $r) {
			$byMp[$r['marketplace'] ?? ''][] = $r;
		}
		$marketplaces = [];
		foreach ($this->db->all('SELECT code, name FROM marketplaces ORDER BY sort') as $m) {
			if ($mp !== null && $m['code'] !== $mp) {
				continue;
			}
			$marketplaces[] = ['marketplace' => $m['code'], 'name' => $m['name']] + self::sum($byMp[$m['code']] ?? []);
		}
		if (isset($byMp[''])) {
			$marketplaces[] = ['marketplace' => null, 'name' => 'Общие расходы'] + self::sum($byMp['']);
		}

		$salesCount = (int) $this->db->value(
			'SELECT COUNT(*) FROM sales WHERE sale_date BETWEEN :from AND :to AND (:mp IS NULL OR marketplace = :mp)',
			['from' => $from, 'to' => $to, 'mp' => $mp],
		);

		$structure = [];
		foreach (self::EXPENSE_TYPES as $code => $name) {
			$key = $code === 'other' ? 'other_expenses' : $code;
			$structure[] = ['type' => $code, 'name' => $name, 'amount' => $total[$key]];
		}

		return [
			'period' => ['from' => $from, 'to' => $to],
			'marketplace' => $mp,
			'kpi' => $total + [
				'sales_count' => $salesCount,
				'stock_value' => $stock['value'],
				'stock_qty' => $stock['qty'],
				'stock_date' => $stock['date'],
				'transit_value' => $stock['transit']['value'],
				'transit_qty' => $stock['transit']['qty'],
			],
			'products' => $products,
			'marketplaces' => $marketplaces,
			'structure' => $structure,
			'daily' => $this->daily($from, $to, $mp),
			'insights' => $this->insights($total, $products, $marketplaces, $structure, $stock, $mp),
		];
	}

	/** Суммы по набору строк отчёта + маржа. */
	public static function sum(array $rows): array
	{
		$keys = ['qty_sold', 'qty_returned', 'revenue', 'cogs', 'commission', 'logistics', 'advertising', 'other_expenses', 'expenses', 'profit', 'qty_uncovered'];
		$s = array_fill_keys($keys, 0);
		foreach ($rows as $r) {
			foreach ($keys as $k) {
				$s[$k] += (int) ($r[$k] ?? 0);
			}
		}
		$s['margin'] = $s['revenue'] > 0 ? round($s['profit'] / $s['revenue'] * 100, 1) : null;
		return $s;
	}

	public function daily(string $from, string $to, ?string $mp): array
	{
		$rows = $this->db->all(
			"SELECT op_date,
			        SUM(CASE WHEN kind = 'revenue' THEN amount ELSE 0 END) AS revenue,
			        SUM(CASE WHEN kind = 'cogs'    THEN amount ELSE 0 END) AS cogs,
			        SUM(CASE WHEN kind = 'expense' THEN amount ELSE 0 END) AS expenses
			 FROM v_pnl_lines
			 WHERE op_date BETWEEN :from AND :to AND (:mp IS NULL OR marketplace = :mp)
			 GROUP BY op_date ORDER BY op_date",
			['from' => $from, 'to' => $to, 'mp' => $mp],
		);
		return array_map(static fn(array $r): array => [
			'date' => $r['op_date'],
			'revenue' => (int) $r['revenue'],
			'cogs' => (int) $r['cogs'],
			'expenses' => (int) $r['expenses'],
			'profit' => (int) $r['revenue'] - (int) $r['cogs'] - (int) $r['expenses'],
		], $rows);
	}

	/** Остатки на дату: партии с остатком, итоги по товарам и в целом. */
	public function stock(string $date): array
	{
		static $sql = null;
		$sql ??= (string) file_get_contents(EXPIM_ROOT . '/sql/stock_at_date.sql');
		$lots = $this->db->all($sql, ['d' => $date]);

		$products = [];
		foreach ($this->db->all('SELECT id, name, sku FROM products WHERE archived = 0 ORDER BY name') as $p) {
			$products[(int) $p['id']] = ['product_id' => (int) $p['id'], 'name' => $p['name'], 'sku' => $p['sku'], 'qty' => 0, 'value' => 0, 'lots' => []];
		}
		$qty = 0;
		$value = 0;
		foreach ($lots as $l) {
			$left = (int) $l['qty_left'];
			if ($left <= 0) {
				continue;
			}
			$pid = (int) $l['product_id'];
			$products[$pid] ??= ['product_id' => $pid, 'name' => $l['product_name'], 'sku' => $l['product_sku'], 'qty' => 0, 'value' => 0, 'lots' => []];
			$v = $left * (int) $l['unit_cost'];
			$products[$pid]['qty'] += $left;
			$products[$pid]['value'] += $v;
			$products[$pid]['lots'][] = [
				'lot_type' => $l['lot_type'], 'lot_id' => (int) $l['lot_id'], 'date' => $l['lot_date'],
				'qty' => (int) $l['lot_qty'], 'left' => $left, 'unit_cost' => (int) $l['unit_cost'], 'value' => $v,
			];
			$qty += $left;
			$value += $v;
		}
		foreach ($products as &$p) {
			$p['avg_cost'] = $p['qty'] > 0 ? intdiv($p['value'], $p['qty']) : null;
		}
		unset($p);
		$list = array_values($products);
		usort($list, static fn(array $a, array $b): int => [$b['value'], $a['name']] <=> [$a['value'], $b['name']]);
		return ['date' => $date, 'qty' => $qty, 'value' => $value, 'products' => $list, 'transit' => $this->transit($date)];
	}

	/**
	 * Товар в пути на дату: заказан не позже даты, а поступил позже (или ещё
	 * не поступил). В остаток и себестоимость не входит — это деньги,
	 * уже отданные поставщику, но ещё не товар на складе.
	 */
	public function transit(string $date): array
	{
		$rows = $this->db->all(
			"SELECT pu.id, pu.order_date, pu.doc_date, pu.product_id, p.name AS product, p.sku, pu.qty, pu.unit_cost,
			        pu.qty * pu.unit_cost AS value, pu.supplier
			 FROM purchases pu JOIN products p ON p.id = pu.product_id
			 WHERE pu.order_date <= :d AND (pu.doc_date IS NULL OR pu.doc_date > :d)
			 ORDER BY pu.order_date, pu.id",
			['d' => $date],
		);
		return [
			'qty' => array_sum(array_map(static fn(array $r): int => (int) $r['qty'], $rows)),
			'value' => array_sum(array_map(static fn(array $r): int => (int) $r['value'], $rows)),
			'items' => $rows,
		];
	}

	/** «Главное за период» — несколько фраз, которые собственник прочитает за десять секунд. */
	private function insights(array $t, array $products, array $mps, array $structure, array $stock, ?string $mp): array
	{
		$out = [];
		if ($t['revenue'] === 0 && $t['expenses'] === 0) {
			return [['tone' => 'info', 'text' => 'За выбранный период продаж и расходов нет. Выберите другой период или добавьте операции.']];
		}

		$tone = $t['profit'] >= 0 ? 'good' : 'bad';
		$out[] = ['tone' => $tone, 'text' => ($t['profit'] >= 0 ? 'Заработали ' : 'Убыток ')
			. Format::money(abs($t['profit'])) . ' с выручки ' . Format::money($t['revenue'])
			. ($t['margin'] !== null ? ', маржинальность ' . self::pct($t['margin']) : '')];

		$sold = array_values(array_filter($products, static fn(array $p): bool => $p['revenue'] !== 0 && $p['product_id'] !== null));
		if (count($sold) > 1) {
			$best = $sold[0];
			$out[] = ['tone' => 'good', 'text' => "Больше всего прибыли — «{$best['name']}»: " . Format::money($best['profit'])
				. ($best['margin'] !== null ? ', маржа ' . self::pct($best['margin']) : '')];
		}
		foreach ($products as $p) {
			if ($p['profit'] < 0 && $p['product_id'] !== null) {
				$out[] = ['tone' => 'bad', 'text' => "«{$p['name']}» в убытке: " . Format::money($p['profit'])];
			}
		}

		// Самое слабое сочетание «товар × площадка» заметно хуже среднего
		if ($t['margin'] !== null) {
			$worst = null;
			foreach ($sold as $p) {
				foreach ($p['by_marketplace'] as $bm) {
					if ($bm['margin'] !== null && $bm['marketplace'] !== null && ($worst === null || $bm['margin'] < $worst['margin'])) {
						$worst = $bm + ['name' => $p['name']];
					}
				}
			}
			if ($worst !== null && $worst['margin'] < $t['margin'] - 5) {
				$out[] = ['tone' => 'warn', 'text' => "Слабее всего «{$worst['name']}» на " . Format::mp($worst['marketplace'])
					. ': маржа ' . self::pct($worst['margin']) . ' против ' . self::pct($t['margin']) . ' в среднем'];
			}
		}

		$exp = array_filter($structure, static fn(array $s): bool => $s['amount'] > 0);
		if ($exp) {
			usort($exp, static fn(array $a, array $b): int => $b['amount'] <=> $a['amount']);
			$top = $exp[0];
			$share = $t['expenses'] > 0 ? (int) round($top['amount'] / $t['expenses'] * 100) : 0;
			$text = 'Крупнейшая статья расходов площадок — ' . mb_strtolower($top['name']) . ': ' . Format::money($top['amount']) . ", {$share}% расходов";
			if ($mp === null && count($mps) > 1) {
				$byMp = array_filter($mps, static fn(array $m): bool => $m['expenses'] > 0 && $m['marketplace'] !== null);
				usort($byMp, static fn(array $a, array $b): int => $b['expenses'] <=> $a['expenses']);
				if ($byMp) {
					$text .= '. Больше всего тратим на ' . Format::mp((string) $byMp[0]['marketplace']) . ': ' . Format::money($byMp[0]['expenses']);
				}
			}
			$out[] = ['tone' => 'info', 'text' => $text];
		}

		if ($stock['value'] > 0) {
			$top = $stock['products'][0];
			$out[] = ['tone' => 'info', 'text' => 'В товарных остатках ' . Format::money($stock['value']) . " ({$stock['qty']} шт.)"
				. (count($stock['products']) > 1 && $top['value'] > 0 ? ", из них «{$top['name']}» — " . Format::money($top['value']) : '')];
		}
		if ($t['qty_uncovered'] > 0) {
			$out[] = ['tone' => 'bad', 'text' => "По {$t['qty_uncovered']} шт. проданного не хватило остатка: себестоимость неизвестна, прибыль завышена. Проверьте поступления"];
		}
		return $out;
	}

	private static function pct(float $v): string
	{
		return str_replace('.', ',', (string) $v) . '%';
	}

	// ─────────────────────────── Расшифровки ───────────────────────────

	/**
	 * Из каких операций сложилась цифра. metric: revenue | cogs | expenses | profit | stock.
	 * Фильтры: период, площадка, товар, тип расхода.
	 */
	public function drill(string $metric, string $from, string $to, ?string $mp, ?int $productId, ?string $type): array
	{
		$f = ['from' => $from, 'to' => $to, 'mp' => $mp, 'pid' => $productId];
		$where = 'BETWEEN :from AND :to AND (:mp IS NULL OR s.marketplace = :mp) AND (:pid IS NULL OR s.product_id = :pid)';

		return match ($metric) {
			'revenue' => ['lines' => $this->db->all(
				"SELECT 'sale' AS kind, s.id AS sale_id, s.sale_date AS date, s.marketplace, p.name AS product,
				        s.qty, s.unit_price AS price, s.qty * s.unit_price AS amount, s.source, s.external_id
				 FROM sales s JOIN products p ON p.id = s.product_id
				 WHERE s.sale_date $where
				 UNION ALL
				 SELECT 'return', s.id, r.return_date, s.marketplace, p.name,
				        -r.qty, s.unit_price, -(r.qty * s.unit_price), r.source, r.external_id
				 FROM returns r JOIN sales s ON s.id = r.sale_id JOIN products p ON p.id = s.product_id
				 WHERE r.return_date $where
				 ORDER BY date, sale_id", $f)],

			'cogs' => ['lines' => $this->db->all(
				"SELECT 'sale' AS kind, s.id AS sale_id, s.sale_date AS date, s.marketplace, p.name AS product,
				        a.qty, a.unit_cost, a.qty * a.unit_cost AS amount, a.lot_type,
				        CASE a.lot_type WHEN 'purchase' THEN pu.doc_date WHEN 'return' THEN rr.return_date END AS lot_date
				 FROM fifo_allocations a
				 JOIN sales s ON s.id = a.sale_id JOIN products p ON p.id = s.product_id
				 LEFT JOIN purchases pu ON a.lot_type = 'purchase' AND pu.id = a.lot_id
				 LEFT JOIN return_layers rl ON a.lot_type = 'return' AND rl.id = a.lot_id
				 LEFT JOIN returns rr ON rr.id = rl.return_id
				 WHERE s.sale_date $where
				 UNION ALL
				 SELECT 'return', s.id, r.return_date, s.marketplace, p.name,
				        -l.qty, l.unit_cost, -(l.qty * l.unit_cost), 'return', pu.doc_date
				 FROM return_layers l
				 JOIN returns r ON r.id = l.return_id JOIN sales s ON s.id = r.sale_id
				 JOIN products p ON p.id = s.product_id
				 LEFT JOIN purchases pu ON pu.id = l.purchase_id
				 WHERE r.return_date $where
				 ORDER BY date, sale_id", $f)],

			'expenses' => ['lines' => $this->db->all(
				"SELECT e.id, e.exp_date AS date, e.marketplace, p.name AS product, e.type, t.name AS type_name,
				        e.amount, e.comment, e.sale_id, e.source
				 FROM expenses e
				 JOIN expense_types t ON t.code = e.type
				 LEFT JOIN products p ON p.id = e.product_id
				 WHERE e.exp_date BETWEEN :from AND :to
				   AND (:mp IS NULL OR e.marketplace = :mp)
				   AND (:pid IS NULL OR e.product_id = :pid)
				   AND (:type IS NULL OR e.type = :type)
				 ORDER BY e.exp_date, e.id", $f + ['type' => $type])],

			'profit' => $this->profitBySale($f),

			'stock' => $this->stock(min($to, date('Y-m-d'))),

			default => throw new ValidationError('Неизвестный показатель', [], 400),
		};
	}

	/**
	 * Прибыль по каждой продаже: выручка − себестоимость − расходы этой продажи.
	 * Расходы без привязки к продаже (реклама по нескольким товарам, хранение)
	 * и возвраты идут отдельными строками — иначе сумма не сошлась бы.
	 */
	private function profitBySale(array $f): array
	{
		$sales = $this->db->all(
			"SELECT s.id AS sale_id, s.sale_date AS date, s.marketplace, p.name AS product, s.qty,
			        s.qty * s.unit_price AS revenue,
			        COALESCE((SELECT SUM(a.qty * a.unit_cost) FROM fifo_allocations a WHERE a.sale_id = s.id), 0) AS cogs,
			        COALESCE((SELECT SUM(e.amount) FROM expenses e
			                  WHERE e.sale_id = s.id AND e.exp_date BETWEEN :from AND :to), 0) AS expenses
			 FROM sales s JOIN products p ON p.id = s.product_id
			 WHERE s.sale_date BETWEEN :from AND :to
			   AND (:mp IS NULL OR s.marketplace = :mp) AND (:pid IS NULL OR s.product_id = :pid)
			 ORDER BY s.sale_date, s.id", $f);
		foreach ($sales as &$s) {
			foreach (['revenue', 'cogs', 'expenses'] as $k) {
				$s[$k] = (int) $s[$k];
			}
			$s['profit'] = $s['revenue'] - $s['cogs'] - $s['expenses'];
		}
		unset($s);

		// Расходы, не попавшие в строки продаж выше: без продажи или с продажей вне периода.
		$other = $this->db->all(
			"SELECT e.id, e.exp_date AS date, e.marketplace, p.name AS product, t.name AS type_name, e.amount, e.comment
			 FROM expenses e
			 JOIN expense_types t ON t.code = e.type
			 LEFT JOIN products p ON p.id = e.product_id
			 LEFT JOIN sales s ON s.id = e.sale_id
			 WHERE e.exp_date BETWEEN :from AND :to
			   AND (:mp IS NULL OR e.marketplace = :mp) AND (:pid IS NULL OR e.product_id = :pid)
			   AND (e.sale_id IS NULL OR s.sale_date NOT BETWEEN :from AND :to
			        OR (:mp IS NOT NULL AND s.marketplace <> :mp) OR (:pid IS NOT NULL AND s.product_id <> :pid))
			 ORDER BY e.exp_date, e.id", $f);

		$returns = $this->db->all(
			"SELECT r.id, r.return_date AS date, s.marketplace, p.name AS product, r.qty, s.id AS sale_id,
			        -(r.qty * s.unit_price) AS revenue,
			        -COALESCE((SELECT SUM(l.qty * l.unit_cost) FROM return_layers l WHERE l.return_id = r.id), 0) AS cogs
			 FROM returns r JOIN sales s ON s.id = r.sale_id JOIN products p ON p.id = s.product_id
			 WHERE r.return_date BETWEEN :from AND :to
			   AND (:mp IS NULL OR s.marketplace = :mp) AND (:pid IS NULL OR s.product_id = :pid)
			 ORDER BY r.return_date, r.id", $f);
		foreach ($returns as &$r) {
			$r['revenue'] = (int) $r['revenue'];
			$r['cogs'] = (int) $r['cogs'];
			$r['profit'] = $r['revenue'] - $r['cogs'];
		}
		unset($r);

		return ['sales' => $sales, 'other_expenses' => $other, 'returns' => $returns];
	}

	/** Карточка продажи: списания по партиям, расходы, возвраты, прибыль. */
	public function sale(int $id): ?array
	{
		$s = $this->db->one(
			'SELECT s.*, p.name AS product, p.sku FROM sales s JOIN products p ON p.id = s.product_id WHERE s.id = ?', [$id]);
		if (!$s) {
			return null;
		}
		$alloc = $this->db->all(
			"SELECT a.qty, a.unit_cost, a.lot_type, a.lot_id,
			        CASE a.lot_type WHEN 'purchase' THEN pu.doc_date WHEN 'return' THEN rr.return_date END AS lot_date,
			        pu.supplier
			 FROM fifo_allocations a
			 LEFT JOIN purchases pu ON a.lot_type = 'purchase' AND pu.id = a.lot_id
			 LEFT JOIN return_layers rl ON a.lot_type = 'return' AND rl.id = a.lot_id
			 LEFT JOIN returns rr ON rr.id = rl.return_id
			 WHERE a.sale_id = ? ORDER BY a.id", [$id]);
		$exp = $this->db->all(
			'SELECT e.id, e.exp_date, e.type, t.name AS type_name, e.amount, e.comment, e.source
			 FROM expenses e JOIN expense_types t ON t.code = e.type WHERE e.sale_id = ? ORDER BY t.sort, e.id', [$id]);
		$ret = $this->db->all(
			'SELECT r.id, r.return_date, r.qty, r.comment, r.source,
			        COALESCE((SELECT SUM(l.qty * l.unit_cost) FROM return_layers l WHERE l.return_id = r.id), 0) AS cogs
			 FROM returns r WHERE r.sale_id = ? ORDER BY r.return_date, r.id', [$id]);

		$revenue = (int) $s['qty'] * (int) $s['unit_price'];
		$cogs = array_sum(array_map(static fn(array $a): int => (int) $a['qty'] * (int) $a['unit_cost'], $alloc));
		$expenses = array_sum(array_map(static fn(array $e): int => (int) $e['amount'], $exp));
		$retQty = array_sum(array_column($ret, 'qty'));
		$retRevenue = (int) $retQty * (int) $s['unit_price'];
		$retCogs = array_sum(array_map('intval', array_column($ret, 'cogs')));

		return [
			'sale' => $s,
			'allocations' => $alloc,
			'expenses' => $exp,
			'returns' => $ret,
			'totals' => [
				'revenue' => $revenue - $retRevenue,
				'cogs' => $cogs - $retCogs,
				'expenses' => $expenses,
				'profit' => $revenue - $retRevenue - ($cogs - $retCogs) - $expenses,
				'returned_qty' => (int) $retQty,
				'returnable_qty' => (int) $s['qty'] - (int) $retQty,
				'uncovered' => array_sum(array_map(static fn(array $a): int => $a['lot_type'] === 'none' ? (int) $a['qty'] : 0, $alloc)),
			],
		];
	}
}
