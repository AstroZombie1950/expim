<?php
declare(strict_types=1);

namespace Expim;

/**
 * Движок FIFO — чистая функция без базы данных.
 *
 * На вход — все поступления, продажи и возвраты ОДНОГО товара,
 * на выход — списания (какая продажа из какой партии сколько забрала),
 * слои возвратов и продажи, которым не хватило остатка.
 *
 * Пересчёт всегда идёт по товару целиком, с начала истории. Это и есть
 * ответ на «данные маркетплейса обновляются задним числом»: поступление,
 * добавленное за прошлую неделю, меняет себестоимость всех продаж после
 * него, и единственный способ гарантировать верный результат — прогнать
 * историю заново. Для одного товара это тысячи операций и миллисекунды;
 * как масштабировать на миллионы — в docs/ARCHITECTURE.md.
 *
 * Порядок событий внутри одного дня: поступления → продажи → возвраты.
 * Товар, пришедший утром, можно продать днём; возврат встаёт на остаток
 * после продаж этого дня (консервативно: его нельзя продать в тот же день).
 */
final class Fifo
{
	private const PRIORITY = ['purchase' => 0, 'sale' => 1, 'return' => 2];

	/**
	 * @param list<array{id:int, date:string, qty:int, unit_cost:int}> $purchases
	 * @param list<array{id:int, date:string, qty:int}>                $sales
	 * @param list<array{id:int, date:string, qty:int, sale_id:int}>   $returns
	 * @return array{
	 *   allocations: list<array{sale_id:int, lot_type:string, lot_key:?string, qty:int, unit_cost:int}>,
	 *   return_layers: list<array{key:string, return_id:int, qty:int, unit_cost:int, purchase_id:?int}>,
	 *   uncovered: array<int, int>,
	 *   errors: list<string>,
	 *   lots: list<array{lot_type:string, lot_key:string, date:string, qty:int, left:int, unit_cost:int}>
	 * }
	 */
	public static function run(array $purchases, array $sales, array $returns): array
	{
		$events = [];
		foreach ($purchases as $p) {
			$events[] = ['type' => 'purchase', 'date' => $p['date'], 'id' => (int) $p['id'], 'row' => $p];
		}
		foreach ($sales as $s) {
			$events[] = ['type' => 'sale', 'date' => $s['date'], 'id' => (int) $s['id'], 'row' => $s];
		}
		foreach ($returns as $r) {
			$events[] = ['type' => 'return', 'date' => $r['date'], 'id' => (int) $r['id'], 'row' => $r];
		}
		usort($events, static fn(array $a, array $b): int =>
			[$a['date'], self::PRIORITY[$a['type']], $a['id']]
			<=> [$b['date'], self::PRIORITY[$b['type']], $b['id']]);

		$lots = [];          // очередь партий в порядке поступления на склад
		$head = 0;           // первая партия, в которой ещё что-то осталось
		$allocations = [];
		$bySale = [];        // sale_id => список его списаний (для возвратов)
		$returned = [];      // sale_id => уже возвращено штук
		$layers = [];
		$uncovered = [];
		$errors = [];

		foreach ($events as $e) {
			$row = $e['row'];
			$qty = (int) $row['qty'];

			if ($e['type'] === 'purchase') {
				$lots[] = [
					'lot_type' => 'purchase', 'lot_key' => 'p:' . $e['id'],
					'purchase_id' => $e['id'], 'date' => $e['date'],
					'qty' => $qty, 'left' => $qty, 'unit_cost' => (int) $row['unit_cost'],
				];
				continue;
			}

			if ($e['type'] === 'sale') {
				$need = $qty;
				$bySale[$e['id']] = [];
				for ($i = $head; $need > 0 && $i < count($lots); $i++) {
					if ($lots[$i]['left'] === 0) {
						continue;
					}
					$take = min($need, $lots[$i]['left']);
					$lots[$i]['left'] -= $take;
					$need -= $take;
					$a = [
						'sale_id' => $e['id'], 'lot_type' => $lots[$i]['lot_type'], 'lot_key' => $lots[$i]['lot_key'],
						'qty' => $take, 'unit_cost' => $lots[$i]['unit_cost'],
						'purchase_id' => $lots[$i]['purchase_id'],
					];
					$allocations[] = $a;
					$bySale[$e['id']][] = $a;
				}
				while ($head < count($lots) && $lots[$head]['left'] === 0) {
					$head++;
				}
				if ($need > 0) {
					// Остатка не хватило. Продажу не теряем: она остаётся в выручке,
					// а себестоимость недостающих штук помечается как неизвестная.
					$a = [
						'sale_id' => $e['id'], 'lot_type' => 'none', 'lot_key' => null,
						'qty' => $need, 'unit_cost' => 0, 'purchase_id' => null,
					];
					$allocations[] = $a;
					$bySale[$e['id']][] = $a;
					$uncovered[$e['id']] = $need;
				}
				continue;
			}

			// Возврат: снимаем списания продажи с конца — последняя списанная
			// партия возвращается первой — и ставим их обратно на остаток.
			$saleId = (int) $row['sale_id'];
			if (!isset($bySale[$saleId])) {
				$errors[] = "Возврат #{$e['id']}: продажа #{$saleId} не найдена или проведена позже возврата";
				continue;
			}
			$already = $returned[$saleId] ?? 0;
			$soldQty = array_sum(array_column($bySale[$saleId], 'qty'));
			if ($already + $qty > $soldQty) {
				$errors[] = "Возврат #{$e['id']}: вернули больше, чем продали ({$soldQty} шт.)";
				continue;
			}
			$returned[$saleId] = $already + $qty;

			$skip = $already;    // столько штук с конца уже вернули прежние возвраты
			$want = $qty;
			$n = 0;
			for ($i = count($bySale[$saleId]) - 1; $i >= 0 && $want > 0; $i--) {
				$a = $bySale[$saleId][$i];
				$avail = $a['qty'];
				if ($skip > 0) {
					$cut = min($skip, $avail);
					$skip -= $cut;
					$avail -= $cut;
				}
				if ($avail === 0) {
					continue;
				}
				$take = min($want, $avail);
				$want -= $take;
				$key = 'r:' . $e['id'] . ':' . $n++;
				$layers[] = [
					'key' => $key, 'return_id' => $e['id'], 'qty' => $take,
					'unit_cost' => $a['unit_cost'], 'purchase_id' => $a['purchase_id'],
				];
				$lots[] = [
					'lot_type' => 'return', 'lot_key' => $key, 'purchase_id' => $a['purchase_id'],
					'date' => $e['date'], 'qty' => $take, 'left' => $take, 'unit_cost' => $a['unit_cost'],
				];
			}
		}

		return [
			'allocations'   => array_map(static fn(array $a): array => [
				'sale_id' => $a['sale_id'], 'lot_type' => $a['lot_type'], 'lot_key' => $a['lot_key'],
				'qty' => $a['qty'], 'unit_cost' => $a['unit_cost'],
			], $allocations),
			'return_layers' => $layers,
			'uncovered'     => $uncovered,
			'errors'        => $errors,
			'lots'          => array_map(static fn(array $l): array => [
				'lot_type' => $l['lot_type'], 'lot_key' => $l['lot_key'], 'date' => $l['date'],
				'qty' => $l['qty'], 'left' => $l['left'], 'unit_cost' => $l['unit_cost'],
			], $lots),
		];
	}
}
