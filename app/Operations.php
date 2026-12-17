<?php
declare(strict_types=1);

namespace Expim;

/**
 * Ручные операции: поступления, продажи, возвраты, расходы, товары.
 *
 * Каждое изменение проходит три шага:
 *   1. проверка полей;
 *   2. проверка последствий: не останется ли продаж без остатка
 *      (Inventory::check прогоняет FIFO с правкой «в уме»);
 *   3. запись + пересчёт FIFO по затронутым товарам — в одной транзакции.
 *
 * Операции, загруженные из API площадок, руками не правятся: источник
 * правды для них — площадка, и следующая синхронизация всё равно вернула
 * бы её версию.
 */
final class Operations
{
	private Inventory $inv;

	public function __construct(private readonly Db $db, private readonly ?int $userId = null)
	{
		$this->inv = new Inventory($db);
	}

	// ─────────────────────────── Списки ───────────────────────────

	/**
	 * Закупки за период — по дате поступления. Закупки в пути показываем
	 * всегда, независимо от периода: это открытые документы, их ждут.
	 */
	public function purchases(string $from, string $to, ?int $productId): array
	{
		return $this->db->all(
			"SELECT pu.id, pu.order_date, pu.doc_date AS date, pu.product_id, p.name AS product, p.sku, pu.qty, pu.unit_cost,
			        pu.qty * pu.unit_cost AS amount, pu.supplier, pu.comment, pu.source,
			        CASE WHEN pu.doc_date IS NULL THEN 'transit' ELSE 'received' END AS status,
			        pu.qty - COALESCE((SELECT SUM(a.qty) FROM fifo_allocations a
			                           WHERE a.lot_type = 'purchase' AND a.lot_id = pu.id), 0) AS qty_left
			 FROM purchases pu JOIN products p ON p.id = pu.product_id
			 WHERE (pu.doc_date BETWEEN :from AND :to OR pu.doc_date IS NULL)
			   AND (:pid IS NULL OR pu.product_id = :pid)
			 ORDER BY pu.doc_date IS NULL DESC, pu.doc_date DESC, pu.order_date DESC, pu.id DESC",
			['from' => $from, 'to' => $to, 'pid' => $productId],
		);
	}

	public function sales(string $from, string $to, ?string $mp, ?int $productId): array
	{
		return $this->db->all(
			"SELECT s.id, s.sale_date AS date, s.marketplace, s.product_id, p.name AS product, p.sku, s.qty, s.unit_price,
			        s.qty * s.unit_price AS amount, s.source, s.external_id, s.comment,
			        COALESCE((SELECT SUM(a.qty * a.unit_cost) FROM fifo_allocations a WHERE a.sale_id = s.id), 0) AS cogs,
			        COALESCE((SELECT SUM(e.amount) FROM expenses e WHERE e.sale_id = s.id), 0) AS expenses,
			        COALESCE((SELECT SUM(r.qty) FROM returns r WHERE r.sale_id = s.id), 0) AS returned,
			        COALESCE((SELECT SUM(a.qty) FROM fifo_allocations a WHERE a.sale_id = s.id AND a.lot_type = 'none'), 0) AS uncovered
			 FROM sales s JOIN products p ON p.id = s.product_id
			 WHERE s.sale_date BETWEEN :from AND :to
			   AND (:mp IS NULL OR s.marketplace = :mp) AND (:pid IS NULL OR s.product_id = :pid)
			 ORDER BY s.sale_date DESC, s.id DESC",
			['from' => $from, 'to' => $to, 'mp' => $mp, 'pid' => $productId],
		);
	}

	public function expenses(string $from, string $to, ?string $mp, ?int $productId, ?string $type): array
	{
		return $this->db->all(
			"SELECT e.id, e.exp_date AS date, e.marketplace, e.product_id, p.name AS product, e.type, t.name AS type_name,
			        e.amount, e.sale_id, s.sale_date, e.comment, e.source
			 FROM expenses e
			 JOIN expense_types t ON t.code = e.type
			 LEFT JOIN products p ON p.id = e.product_id
			 LEFT JOIN sales s ON s.id = e.sale_id
			 WHERE e.exp_date BETWEEN :from AND :to
			   AND (:mp IS NULL OR e.marketplace = :mp) AND (:pid IS NULL OR e.product_id = :pid)
			   AND (:type IS NULL OR e.type = :type)
			 ORDER BY e.exp_date DESC, e.id DESC",
			['from' => $from, 'to' => $to, 'mp' => $mp, 'pid' => $productId, 'type' => $type],
		);
	}

	public function products(): array
	{
		$rows = $this->db->all(
			"SELECT p.id, p.sku, p.name, p.archived,
			        (SELECT external_id FROM product_listings WHERE product_id = p.id AND marketplace = 'ozon' ORDER BY id LIMIT 1) AS ozon_id,
			        (SELECT external_id FROM product_listings WHERE product_id = p.id AND marketplace = 'wb'   ORDER BY id LIMIT 1) AS wb_id,
			        (SELECT COUNT(*) FROM purchases WHERE product_id = p.id) +
			        (SELECT COUNT(*) FROM sales WHERE product_id = p.id) +
			        (SELECT COUNT(*) FROM expenses WHERE product_id = p.id) AS ops
			 FROM products p ORDER BY p.archived, p.name",
		);
		foreach ($rows as &$r) {
			$r['ops'] = (int) $r['ops'];
			$r['archived'] = (bool) $r['archived'];
		}
		return $rows;
	}

	// ─────────────────────────── Закупки ───────────────────────────

	/**
	 * Закупка: дата заказа обязательна, дата поступления — нет.
	 * Пустая дата поступления = товар в пути: партии FIFO нет, на
	 * себестоимость и остатки закупка не влияет, пока её не примут.
	 */
	public function savePurchase(array $data, ?int $id = null): int
	{
		$in = new Input($data);
		$date = $in->date('date', false);
		// без даты заказа считаем, что заказали в день поступления (так приходят старые документы и API)
		$order = $in->date('order_date', $date === null) ?? $date;
		$pid = $this->productField($in);
		$qty = $in->int('qty', 1, 1_000_000);
		$cost = $in->money('unit_cost', true, true, 'Цена закупки');
		$supplier = $in->str('supplier', 200, false, 'Поставщик');
		$comment = $in->str('comment', 500, false, 'Комментарий');
		$in->check();
		if ($date !== null && $date < $order) {
			throw new ValidationError('Проверьте выделенные поля', ['date' => 'Поступление не может быть раньше заказа (' . Format::date($order) . ')']);
		}

		$old = $id ? $this->editable('purchases', $id, 'Закупка') : null;
		$row = ['id' => $id ?? Inventory::NEW_ID, 'date' => $date, 'qty' => $qty, 'unit_cost' => $cost];

		// Правка могла увести партию у продаж (сдвинули дату, убрали поступление,
		// сменили товар): проверяем и новый товар, и прежний.
		$this->guard($pid, static function (array $h) use ($row, $id): array {
			$h['purchases'] = array_values(array_filter($h['purchases'], static fn(array $p): bool => (int) $p['id'] !== $id));
			if ($row['date'] !== null) {
				$h['purchases'][] = $row;
			}
			return $h;
		});
		if ($old && (int) $old['product_id'] !== $pid) {
			$this->guard((int) $old['product_id'], static function (array $h) use ($id): array {
				$h['purchases'] = array_values(array_filter($h['purchases'], static fn(array $p): bool => (int) $p['id'] !== $id));
				return $h;
			});
		}

		return $this->db->tx(function () use ($id, $old, $order, $date, $pid, $qty, $cost, $supplier, $comment): int {
			$fields = ['order_date' => $order, 'doc_date' => $date, 'product_id' => $pid, 'qty' => $qty, 'unit_cost' => $cost,
				'supplier' => $supplier, 'comment' => $comment, 'updated_at' => gmdate('Y-m-d H:i:s')];
			if ($id) {
				$this->db->update('purchases', $fields, $id);
			} else {
				$id = $this->db->insert('purchases', $fields);
			}
			$this->inv->recalc($pid);
			if ($old && (int) $old['product_id'] !== $pid) {
				$this->inv->recalc((int) $old['product_id']);
			}
			$this->audit($old ? 'purchase.update' : 'purchase.create', 'purchase', $id,
				self::purchaseLabel($order, $date) . " · {$qty} шт. × " . Format::money($cost));
			return $id;
		});
	}

	/** Принять закупку в пути: товар поступил на склад и встал в очередь FIFO. */
	public function receivePurchase(int $id, array $data): void
	{
		$old = $this->editable('purchases', $id, 'Закупка');
		if ($old['doc_date'] !== null) {
			throw new ValidationError('Закупка уже принята ' . Format::date((string) $old['doc_date']), [], 409);
		}
		$in = new Input($data);
		$date = $in->date('date');
		$in->check();
		if ($date < $old['order_date']) {
			throw new ValidationError('Проверьте выделенные поля', ['date' => 'Поступление не может быть раньше заказа (' . Format::date((string) $old['order_date']) . ')']);
		}
		// Новая партия остатка только добавляет — проверка продаж не нужна.
		$this->db->tx(function () use ($id, $old, $date): void {
			$this->db->update('purchases', ['doc_date' => $date, 'updated_at' => gmdate('Y-m-d H:i:s')], $id);
			$this->inv->recalc((int) $old['product_id']);
			$this->audit('purchase.receive', 'purchase', $id, 'Поступила ' . Format::date($date) . " · {$old['qty']} шт.");
		});
	}

	public function deletePurchase(int $id): void
	{
		$old = $this->editable('purchases', $id, 'Закупка');
		$this->guard((int) $old['product_id'], static function (array $h) use ($id): array {
			$h['purchases'] = array_values(array_filter($h['purchases'], static fn(array $p): bool => (int) $p['id'] !== $id));
			return $h;
		}, 'Удалить нельзя. ');
		$this->db->tx(function () use ($id, $old): void {
			$this->db->run('DELETE FROM purchases WHERE id = ?', [$id]);
			$this->inv->recalc((int) $old['product_id']);
			$this->audit('purchase.delete', 'purchase', $id,
				self::purchaseLabel((string) $old['order_date'], $old['doc_date']) . " · {$old['qty']} шт.");
		});
	}

	private static function purchaseLabel(string $order, ?string $received): string
	{
		return $received !== null
			? 'поступила ' . Format::date($received)
			: 'заказ ' . Format::date($order) . ', в пути';
	}

	// ─────────────────────────── Продажи ───────────────────────────

	/** Расходы, которые можно указать прямо в форме продажи. */
	public const SALE_EXPENSES = ['commission', 'logistics', 'advertising'];

	public function saveSale(array $data, ?int $id = null): int
	{
		$in = new Input($data);
		$date = $in->date('date');
		$mp = $in->in('marketplace', ['ozon', 'wb'], true, 'Выберите площадку');
		$pid = $this->productField($in);
		$qty = $in->int('qty', 1, 1_000_000);
		$price = $in->money('unit_price', true, true, 'Цена');
		$comment = $in->str('comment', 500, false, 'Комментарий');
		$exp = [];
		foreach (self::SALE_EXPENSES as $t) {
			$exp[$t] = $in->money("exp_{$t}", false, true, 'Сумма');
		}
		$in->check();

		$old = $id ? $this->editable('sales', $id, 'Продажа') : null;
		if ($old) {
			$returned = (int) $this->db->value('SELECT COALESCE(SUM(qty), 0) FROM returns WHERE sale_id = ?', [$id]);
			if ($qty < $returned) {
				throw new ValidationError('Проверьте выделенные поля', ['qty' => "По продаже уже оформлен возврат {$returned} шт. — меньше нельзя"]);
			}
			if ($returned > 0 && (int) $old['product_id'] !== $pid) {
				throw new ValidationError('Проверьте выделенные поля', ['product_id' => 'По продаже есть возврат — товар поменять нельзя']);
			}
			$firstReturn = $this->db->value('SELECT MIN(return_date) FROM returns WHERE sale_id = ?', [$id]);
			if ($firstReturn !== null && $date > $firstReturn) {
				throw new ValidationError('Проверьте выделенные поля', ['date' => 'Возврат оформлен ' . Format::date((string) $firstReturn) . ' — продажа не может быть позже']);
			}
		}

		$row = ['id' => $id ?? Inventory::NEW_ID, 'date' => $date, 'qty' => $qty, 'marketplace' => $mp];
		$this->guard($pid, static function (array $h) use ($row, $id): array {
			$h['sales'] = array_values(array_filter($h['sales'], static fn(array $s): bool => (int) $s['id'] !== $id));
			$h['sales'][] = $row;
			return $h;
		});

		return $this->db->tx(function () use ($id, $old, $date, $mp, $pid, $qty, $price, $comment, $exp): int {
			$fields = ['sale_date' => $date, 'marketplace' => $mp, 'product_id' => $pid, 'qty' => $qty,
				'unit_price' => $price, 'comment' => $comment, 'updated_at' => gmdate('Y-m-d H:i:s')];
			if ($id) {
				$this->db->update('sales', $fields, $id);
			} else {
				$id = $this->db->insert('sales', $fields);
			}

			// Расходы из формы продажи: по одному на тип, привязаны к продаже.
			foreach ($exp as $type => $amount) {
				$rows = $this->db->all("SELECT id FROM expenses WHERE sale_id = ? AND type = ? AND source = 'manual'", [$id, $type]);
				if (count($rows) > 1) {
					continue;   // несколько расходов одного типа — правятся на вкладке «Расходы»
				}
				$eid = $rows[0]['id'] ?? null;
				if ($amount === null || $amount === 0) {
					if ($eid) {
						$this->db->run('DELETE FROM expenses WHERE id = ?', [$eid]);
					}
					continue;
				}
				$e = ['exp_date' => $date, 'marketplace' => $mp, 'product_id' => $pid, 'sale_id' => $id,
					'type' => $type, 'amount' => $amount, 'updated_at' => gmdate('Y-m-d H:i:s')];
				$eid ? $this->db->update('expenses', $e, (int) $eid) : $this->db->insert('expenses', $e);
			}

			$this->inv->recalc($pid);
			if ($old && (int) $old['product_id'] !== $pid) {
				$this->inv->recalc((int) $old['product_id']);
			}
			$this->audit($old ? 'sale.update' : 'sale.create', 'sale', $id,
				Format::date($date) . ' · ' . Format::mp($mp) . " · {$qty} шт. × " . Format::money($price));
			return $id;
		});
	}

	/**
	 * Расчёт до сохранения: из каких партий спишется продажа и во что
	 * обойдётся. Ничего не пишет — тот же прогон FIFO, что и при сохранении.
	 * Неполные поля формы — не ошибка: просто нечего показать (null).
	 */
	public function previewSale(array $data, ?int $id = null): ?array
	{
		$in = new Input($data);
		$date = $in->date('date');
		$pid = $this->productField($in);
		$qty = $in->int('qty', 1, 1_000_000);
		try {
			$in->check();
		} catch (ValidationError) {
			return null;
		}

		$sid = $id ?? Inventory::NEW_ID;
		$h = $this->inv->history($pid);
		$h['sales'] = array_values(array_filter($h['sales'], static fn(array $s): bool => (int) $s['id'] !== $sid));
		$h['sales'][] = ['id' => $sid, 'date' => $date, 'qty' => $qty, 'marketplace' => ''];
		$res = Fifo::run($h['purchases'], $h['sales'], $h['returns']);

		$lotDates = array_column($res['lots'], 'date', 'lot_key');
		$lots = [];
		$cogs = 0;
		$uncovered = 0;
		foreach ($res['allocations'] as $a) {
			if ((int) $a['sale_id'] !== $sid) {
				continue;
			}
			if ($a['lot_type'] === 'none') {
				$uncovered += (int) $a['qty'];
				continue;
			}
			$lots[] = ['lot_type' => $a['lot_type'], 'date' => $lotDates[$a['lot_key']] ?? null,
				'qty' => (int) $a['qty'], 'unit_cost' => (int) $a['unit_cost']];
			$cogs += (int) $a['qty'] * (int) $a['unit_cost'];
		}
		return [
			'qty' => $qty, 'cogs' => $cogs, 'uncovered' => $uncovered, 'lots' => $lots,
			'transit_qty' => $this->inv->transitQty($pid),
		];
	}

	public function deleteSale(int $id): void
	{
		$old = $this->editable('sales', $id, 'Продажа');
		$retIds = array_map('intval', array_column($this->db->all('SELECT id FROM returns WHERE sale_id = ?', [$id]), 'id'));
		$this->guard((int) $old['product_id'], static function (array $h) use ($id, $retIds): array {
			$h['sales'] = array_values(array_filter($h['sales'], static fn(array $s): bool => (int) $s['id'] !== $id));
			$h['returns'] = array_values(array_filter($h['returns'], static fn(array $r): bool => !in_array((int) $r['id'], $retIds, true)));
			return $h;
		}, 'Удалить нельзя: возврат по этой продаже уже продан дальше. ');
		$this->db->tx(function () use ($id, $old): void {
			$this->db->run("DELETE FROM expenses WHERE sale_id = ? AND source = 'manual'", [$id]);
			$this->db->run('DELETE FROM sales WHERE id = ?', [$id]);
			$this->inv->recalc((int) $old['product_id']);
			$this->audit('sale.delete', 'sale', $id, Format::date($old['sale_date']) . ' · ' . Format::mp($old['marketplace']) . " · {$old['qty']} шт.");
		});
	}

	/** Сколько ручных расходов каждого типа привязано к продаже — для формы редактирования. */
	public function saleExpenseFields(int $id): array
	{
		$out = [];
		foreach (self::SALE_EXPENSES as $t) {
			$rows = $this->db->all("SELECT amount FROM expenses WHERE sale_id = ? AND type = ? AND source = 'manual'", [$id, $t]);
			$out[$t] = ['count' => count($rows), 'amount' => count($rows) === 1 ? (int) $rows[0]['amount'] : null];
		}
		return $out;
	}

	// ─────────────────────────── Возвраты ───────────────────────────

	public function saveReturn(array $data): int
	{
		$in = new Input($data);
		$saleId = $in->id('sale_id', true, 'Продажа не найдена');
		$date = $in->date('date');
		$qty = $in->int('qty', 1, 1_000_000);
		$comment = $in->str('comment', 500, false, 'Комментарий');
		$in->check();

		$sale = $this->db->one('SELECT * FROM sales WHERE id = ?', [$saleId])
			?? throw new ValidationError('Продажа не найдена', [], 404);
		$returned = (int) $this->db->value('SELECT COALESCE(SUM(qty), 0) FROM returns WHERE sale_id = ?', [$saleId]);
		$can = (int) $sale['qty'] - $returned;
		if ($can <= 0) {
			throw new ValidationError('По этой продаже уже вернули всё', ['qty' => 'Возвращать нечего']);
		}
		if ($qty > $can) {
			$in->fail('qty', "Можно вернуть не больше {$can} шт.");
		}
		if ($date < $sale['sale_date']) {
			$in->fail('date', 'Возврат не может быть раньше продажи (' . Format::date($sale['sale_date']) . ')');
		}
		$in->check();

		return $this->db->tx(function () use ($sale, $saleId, $date, $qty, $comment): int {
			$id = $this->db->insert('returns', ['return_date' => $date, 'sale_id' => $saleId, 'qty' => $qty, 'comment' => $comment]);
			$this->inv->recalc((int) $sale['product_id']);
			$this->audit('return.create', 'return', $id, Format::date($date) . " · {$qty} шт. по продаже #{$saleId}");
			return $id;
		});
	}

	public function deleteReturn(int $id): void
	{
		$r = $this->db->one('SELECT r.*, s.product_id FROM returns r JOIN sales s ON s.id = r.sale_id WHERE r.id = ?', [$id])
			?? throw new ValidationError('Возврат не найден', [], 404);
		if ($r['source'] !== 'manual') {
			throw new ValidationError('Возврат загружен из ' . Format::mp($r['source']) . ' — правится только на стороне площадки', [], 409);
		}
		$this->guard((int) $r['product_id'], static function (array $h) use ($id): array {
			$h['returns'] = array_values(array_filter($h['returns'], static fn(array $x): bool => (int) $x['id'] !== $id));
			return $h;
		}, 'Удалить нельзя: возвращённый товар уже продан дальше. ');
		$this->db->tx(function () use ($id, $r): void {
			$this->db->run('DELETE FROM returns WHERE id = ?', [$id]);
			$this->inv->recalc((int) $r['product_id']);
			$this->audit('return.delete', 'return', $id, Format::date($r['return_date']) . " · {$r['qty']} шт.");
		});
	}

	// ─────────────────────────── Расходы ───────────────────────────

	public function saveExpense(array $data, ?int $id = null): int
	{
		$in = new Input($data);
		$date = $in->date('date');
		$type = $in->in('type', array_column($this->db->all('SELECT code FROM expense_types'), 'code'), true, 'Выберите статью расхода');
		$amount = $in->money('amount', true, false);
		$mp = $in->in('marketplace', ['ozon', 'wb'], false);
		$pid = $in->id('product_id', false);
		$saleId = $in->id('sale_id', false);
		$comment = $in->str('comment', 500, false, 'Комментарий');
		if ($pid !== null && !$this->db->value('SELECT 1 FROM products WHERE id = ?', [$pid])) {
			$in->fail('product_id', 'Товар не найден');
		}
		if ($saleId !== null) {
			$sale = $this->db->one('SELECT marketplace, product_id FROM sales WHERE id = ?', [$saleId]);
			if (!$sale) {
				$in->fail('sale_id', 'Продажа не найдена');
			} else {
				// продажа однозначно задаёт площадку и товар
				$mp = $sale['marketplace'];
				$pid = (int) $sale['product_id'];
			}
		}
		$in->check();

		$old = $id ? $this->editable('expenses', $id, 'Расход') : null;
		return $this->db->tx(function () use ($id, $old, $date, $type, $amount, $mp, $pid, $saleId, $comment): int {
			$fields = ['exp_date' => $date, 'type' => $type, 'amount' => $amount, 'marketplace' => $mp,
				'product_id' => $pid, 'sale_id' => $saleId, 'comment' => $comment, 'updated_at' => gmdate('Y-m-d H:i:s')];
			if ($id) {
				$this->db->update('expenses', $fields, $id);
			} else {
				$id = $this->db->insert('expenses', $fields);
			}
			$this->audit($old ? 'expense.update' : 'expense.create', 'expense', $id,
				Format::date($date) . ' · ' . Format::money($amount));
			return $id;
		});
	}

	public function deleteExpense(int $id): void
	{
		$old = $this->editable('expenses', $id, 'Расход');
		$this->db->tx(function () use ($id, $old): void {
			$this->db->run('DELETE FROM expenses WHERE id = ?', [$id]);
			$this->audit('expense.delete', 'expense', $id, Format::date($old['exp_date']) . ' · ' . Format::money((int) $old['amount']));
		});
	}

	// ─────────────────────────── Товары ───────────────────────────

	public function saveProduct(array $data, ?int $id = null): int
	{
		$in = new Input($data);
		$name = $in->str('name', 120, true, 'Название');
		$sku = $in->str('sku', 40, true, 'Артикул');
		$ozon = $in->str('ozon_id', 20, false, 'SKU Ozon');
		$wb = $in->str('wb_id', 20, false, 'nmID WB');
		if ($ozon !== null && !ctype_digit($ozon)) {
			$in->fail('ozon_id', 'SKU Ozon — только цифры');
		}
		if ($wb !== null && !ctype_digit($wb)) {
			$in->fail('wb_id', 'nmID WB — только цифры');
		}
		if ($sku !== null && $this->db->value('SELECT 1 FROM products WHERE sku = ? AND id <> ?', [$sku, $id ?? 0])) {
			$in->fail('sku', 'Такой артикул уже есть');
		}
		foreach (['ozon' => $ozon, 'wb' => $wb] as $mp => $ext) {
			if ($ext !== null) {
				$other = $this->db->value(
					'SELECT p.name FROM product_listings l JOIN products p ON p.id = l.product_id
					 WHERE l.marketplace = ? AND l.external_id = ? AND l.product_id <> ?', [$mp, $ext, $id ?? 0]);
				if ($other !== null) {
					$in->fail("{$mp}_id", "Уже привязан к «{$other}»");
				}
			}
		}
		$in->check();
		if ($id && !$this->db->value('SELECT 1 FROM products WHERE id = ?', [$id])) {
			throw new ValidationError('Товар не найден', [], 404);
		}

		return $this->db->tx(function () use ($id, $name, $sku, $ozon, $wb): int {
			if ($id) {
				$this->db->update('products', ['name' => $name, 'sku' => $sku, 'updated_at' => gmdate('Y-m-d H:i:s')], $id);
			} else {
				$id = $this->db->insert('products', ['name' => $name, 'sku' => $sku]);
			}
			foreach (['ozon' => $ozon, 'wb' => $wb] as $mp => $ext) {
				$cur = $this->db->one('SELECT id FROM product_listings WHERE product_id = ? AND marketplace = ? ORDER BY id LIMIT 1', [$id, $mp]);
				if ($ext === null) {
					if ($cur) {
						$this->db->run('DELETE FROM product_listings WHERE id = ?', [$cur['id']]);
					}
				} elseif ($cur) {
					$this->db->update('product_listings', ['external_id' => $ext], (int) $cur['id']);
				} else {
					$this->db->insert('product_listings', ['product_id' => $id, 'marketplace' => $mp, 'external_id' => $ext, 'offer_id' => $sku]);
				}
			}
			$this->audit('product.save', 'product', $id, "{$sku} · {$name}");
			return $id;
		});
	}

	/** Товар с операциями не удаляется, а уходит в архив: история должна остаться. */
	public function deleteProduct(int $id): string
	{
		$p = $this->db->one('SELECT * FROM products WHERE id = ?', [$id]) ?? throw new ValidationError('Товар не найден', [], 404);
		$ops = (int) $this->db->value(
			'SELECT (SELECT COUNT(*) FROM purchases WHERE product_id = :id) + (SELECT COUNT(*) FROM sales WHERE product_id = :id)
			      + (SELECT COUNT(*) FROM expenses WHERE product_id = :id)', ['id' => $id]);
		return $this->db->tx(function () use ($id, $p, $ops): string {
			if ($ops > 0) {
				$this->db->update('products', ['archived' => 1], $id);
				$this->audit('product.archive', 'product', $id, $p['name']);
				return 'archived';
			}
			$this->db->run('DELETE FROM products WHERE id = ?', [$id]);
			$this->audit('product.delete', 'product', $id, $p['name']);
			return 'deleted';
		});
	}

	public function restoreProduct(int $id): void
	{
		$this->db->update('products', ['archived' => 0], $id);
		$this->audit('product.restore', 'product', $id, null);
	}

	// ─────────────────────────── Служебное ───────────────────────────

	private function productField(Input $in): ?int
	{
		$pid = $in->id('product_id', true, 'Выберите товар');
		if ($pid !== null) {
			$p = $this->db->one('SELECT archived FROM products WHERE id = ?', [$pid]);
			if (!$p) {
				$in->fail('product_id', 'Товар не найден');
			} elseif ((int) $p['archived'] === 1) {
				$in->fail('product_id', 'Товар в архиве — сначала верните его');
			}
		}
		return $pid;
	}

	/** Строка существует и введена руками — иначе понятная ошибка. */
	private function editable(string $table, int $id, string $what): array
	{
		$row = $this->db->one("SELECT * FROM {$table} WHERE id = ?", [$id])
			?? throw new ValidationError("{$what}: запись не найдена — возможно, её уже удалили", [], 404);
		if ($row['source'] !== 'manual') {
			throw new ValidationError(
				"{$what} — операция загружена из " . Format::mp($row['source']) . '. Такие операции правит площадка, у нас изменения появятся после синхронизации',
				[], 409);
		}
		return $row;
	}

	private function guard(int $productId, callable $mutate, string $prefix = ''): void
	{
		$err = $this->inv->check($productId, $mutate);
		if ($err !== null) {
			throw new ValidationError($prefix . $err, [], 409);
		}
	}

	public function audit(string $action, ?string $entity, ?int $entityId, ?string $details): void
	{
		$this->db->insert('audit_log', [
			'user_id' => $this->userId, 'action' => $action, 'entity' => $entity,
			'entity_id' => $entityId, 'details' => $details,
		]);
	}
}
