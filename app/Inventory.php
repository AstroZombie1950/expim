<?php
declare(strict_types=1);

namespace Expim;

/**
 * Связь движка FIFO с базой: загрузить историю товара, прогнать движок,
 * записать списания. И проверка «а что будет, если…» перед сохранением
 * ручной операции.
 */
final class Inventory
{
	/** Временный id новой операции при проверке: больше любого настоящего, поэтому внутри дня встаёт последней. */
	public const NEW_ID = PHP_INT_MAX - 1;

	public function __construct(private readonly Db $db)
	{
	}

	/** История товара в формате, который ждёт Fifo::run(). */
	public function history(int $productId): array
	{
		return [
			'purchases' => $this->db->all(
				// закупка в пути — ещё не партия: продать из неё нельзя
				'SELECT id, doc_date AS date, qty, unit_cost FROM purchases WHERE product_id = ? AND doc_date IS NOT NULL',
				[$productId],
			),
			'sales' => $this->db->all(
				'SELECT id, sale_date AS date, qty, marketplace FROM sales WHERE product_id = ?',
				[$productId],
			),
			'returns' => $this->db->all(
				'SELECT r.id, r.return_date AS date, r.qty, r.sale_id
				 FROM returns r JOIN sales s ON s.id = r.sale_id WHERE s.product_id = ?',
				[$productId],
			),
		];
	}

	/** Пересчитать списания товара и записать их. Возвращает результат движка. */
	public function recalc(int $productId): array
	{
		return $this->db->tx(function () use ($productId): array {
			$h = $this->history($productId);
			$res = Fifo::run($h['purchases'], $h['sales'], $h['returns']);

			$saleIds = array_column($h['sales'], 'id');
			$returnIds = array_column($h['returns'], 'id');
			if ($saleIds) {
				$in = implode(',', array_map('intval', $saleIds));
				$this->db->run("DELETE FROM fifo_allocations WHERE sale_id IN ($in)");
			}
			if ($returnIds) {
				$in = implode(',', array_map('intval', $returnIds));
				$this->db->run("DELETE FROM return_layers WHERE return_id IN ($in)");
			}

			// Сначала слои возвратов: списания из них ссылаются на их id.
			$layerIds = [];
			foreach ($res['return_layers'] as $l) {
				$layerIds[$l['key']] = $this->db->insert('return_layers', [
					'return_id'   => $l['return_id'],
					'qty'         => $l['qty'],
					'unit_cost'   => $l['unit_cost'],
					'purchase_id' => $l['purchase_id'],
				]);
			}
			foreach ($res['allocations'] as $a) {
				$lotId = match ($a['lot_type']) {
					'purchase' => (int) substr((string) $a['lot_key'], 2),
					'return'   => $layerIds[$a['lot_key']],
					default    => null,
				};
				$this->db->insert('fifo_allocations', [
					'sale_id'   => $a['sale_id'],
					'lot_type'  => $a['lot_type'],
					'lot_id'    => $lotId,
					'qty'       => $a['qty'],
					'unit_cost' => $a['unit_cost'],
				]);
			}
			return $res;
		});
	}

	public function recalcAll(): void
	{
		$this->db->tx(function (): void {
			foreach ($this->db->all('SELECT id FROM products') as $p) {
				$this->recalc((int) $p['id']);
			}
		});
	}

	/**
	 * Проверка ручной правки до сохранения.
	 *
	 * $mutate получает историю товара и возвращает её изменённой (добавлена
	 * продажа, удалено поступление…). Если после правки появляются продажи
	 * без остатка, которых не было до неё, — правку отклоняем и объясняем
	 * почему. Уже существующие «дыры» (например, из импорта) не мешают
	 * вносить несвязанные операции.
	 *
	 * @param callable(array): array $mutate
	 * @return string|null текст ошибки или null, если всё в порядке
	 */
	public function check(int $productId, callable $mutate): ?string
	{
		$before = $this->history($productId);
		$after = $mutate($before);

		$r0 = Fifo::run($before['purchases'], $before['sales'], $before['returns']);
		$r1 = Fifo::run($after['purchases'], $after['sales'], $after['returns']);

		if ($r1['errors'] && count($r1['errors']) > count($r0['errors'])) {
			return end($r1['errors']);
		}

		$worse = [];
		foreach ($r1['uncovered'] as $saleId => $qty) {
			if ($qty > ($r0['uncovered'][$saleId] ?? 0)) {
				$worse[$saleId] = $qty;
			}
		}
		if (!$worse) {
			return null;
		}

		$sales = [];
		foreach ($after['sales'] as $s) {
			$sales[$s['id']] = $s;
		}
		$name = (string) $this->db->value('SELECT name FROM products WHERE id = ?', [$productId]);
		$saleId = array_key_first($worse);
		$s = $sales[$saleId] ?? null;
		$missing = $worse[$saleId];

		if ($s === null) {
			return "Не хватает остатка «{$name}»: не покрыто {$missing} шт.";
		}
		$isNew = $saleId === self::NEW_ID;
		$what = $isNew ? 'Эта продажа' : 'Продажа от ' . Format::date($s['date']) . ' (' . Format::mp($s['marketplace'] ?? '') . ')';
		$free = (int) $s['qty'] - $missing;
		return "Не хватает остатка «{$name}». {$what} — {$s['qty']} шт., "
			. "а на " . Format::date($s['date']) . " свободно только {$free} шт. "
			. ($this->transitQty($productId) > 0
				? 'Сначала примите закупку в пути (' . $this->transitQty($productId) . ' шт.) или оформите новую.'
				: 'Сначала оформите закупку.');
	}

	/** Сколько товара заказано, но ещё не поступило. */
	public function transitQty(int $productId): int
	{
		return (int) $this->db->value('SELECT COALESCE(SUM(qty), 0) FROM purchases WHERE product_id = ? AND doc_date IS NULL', [$productId]);
	}
}
