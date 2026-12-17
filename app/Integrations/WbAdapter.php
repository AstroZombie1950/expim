<?php
declare(strict_types=1);

namespace Expim\Integrations;

use Expim\Money;

/**
 * Wildberries: детализация отчёта о реализации и списания за рекламу.
 *
 * В отчёте WB продажа, логистика и корректировки — отдельные строки,
 * связанные общим srid (идентификатор заказа). Корректировки приходят
 * в отчётах следующих недель, но относятся к исходной продаже, поэтому
 * датой расхода берём дату продажи (sale_dt), а не дату отчёта (rr_dt):
 * в управленческом учёте расход должен лечь в тот период, где была
 * выручка. Именно так «данные обновляются задним числом».
 */
final class WbAdapter implements Adapter
{
	public function marketplace(): string
	{
		return 'wb';
	}

	public function fetch(Transport $t, string $from, string $to): array
	{
		$out = [];

		// Отчёт отдаётся порциями: следующая начинается после последнего rrd_id,
		// пустой ответ — конец отчёта.
		$rrdid = 0;
		$seen = [];
		while (true) {
			$rows = $t->call('/api/v5/supplier/reportDetailByPeriod', [
				'dateFrom' => $from, 'dateTo' => $to, 'limit' => 100000, 'rrdid' => $rrdid,
			]);
			$fresh = 0;
			foreach (is_array($rows) ? $rows : [] as $row) {
				$id = (int) $row['rrd_id'];
				if (isset($seen[$id])) {
					continue;
				}
				$seen[$id] = true;
				$fresh++;
				$rrdid = max($rrdid, $id);
				$out[] = [
					'kind' => 'realization',
					'external_id' => (string) $id,
					'op_date' => substr((string) $row['sale_dt'], 0, 10),
					'payload' => $row,
				];
			}
			if ($fresh === 0) {
				break;
			}
		}

		// Реклама: списания по кампаниям + состав кампаний (какие nmID в какой).
		$nmsByAdvert = [];
		foreach ($t->call('/adv/v1/promotion/adverts', []) ?: [] as $a) {
			$nmsByAdvert[(int) $a['advertId']] = $a['nms'] ?? [];
		}
		foreach ($t->call('/adv/v1/upd', ['from' => $from, 'to' => $to]) ?: [] as $u) {
			$date = substr((string) $u['updTime'], 0, 10);
			if ($date < $from || $date > $to) {
				continue;
			}
			$u['_nms'] = $nmsByAdvert[(int) $u['advertId']] ?? [];
			$out[] = [
				'kind' => 'ad_spend',
				'external_id' => $u['advertId'] . ':' . $u['updTime'] . ':' . $u['updNum'],
				'op_date' => $date,
				'payload' => $u,
			];
		}
		return $out;
	}

	public function records(string $kind, array $p): array
	{
		if ($kind === 'ad_spend') {
			$amount = Money::fromRub($p['updSum']);
			$nms = $p['_nms'] ?? [];
			if ($amount === 0) {
				return [];
			}
			// Кампания на один товар — расход на него. На несколько — на площадку
			// без товара: делить поровну значило бы выдумать цифру.
			return [[
				'type' => 'expense',
				'external_id' => 'adv:' . $p['advertId'] . ':' . $p['updTime'] . ':' . $p['updNum'],
				'date' => substr((string) $p['updTime'], 0, 10),
				'listing' => count($nms) === 1 ? (string) $nms[0] : null,
				'expense_type' => 'advertising',
				'amount' => $amount,
				'sale_ref' => null,
				'link_same_day' => count($nms) === 1,
				'comment' => 'Кампания «' . ($p['campName'] ?? $p['advertId']) . '»',
			]];
		}

		$date = substr((string) $p['sale_dt'], 0, 10);
		$nm = (string) $p['nm_id'];
		$srid = (string) $p['srid'];
		$rrd = (string) $p['rrd_id'];
		$op = (string) $p['supplier_oper_name'];
		$records = [];

		if ($op === 'Продажа' && (int) $p['quantity'] > 0) {
			$qty = (int) $p['quantity'];
			$records[] = [
				'type' => 'sale', 'external_id' => $srid, 'date' => $date, 'listing' => $nm,
				'qty' => $qty, 'unit_price' => intdiv(Money::fromRub($p['retail_price_withdisc_rub']), $qty),
			];
		} elseif ($op === 'Возврат' && (int) $p['quantity'] > 0) {
			$records[] = [
				'type' => 'return', 'external_id' => "rrd:{$rrd}", 'date' => substr((string) $p['rr_dt'], 0, 10),
				'sale_ref' => $srid, 'qty' => (int) $p['quantity'], 'listing' => $nm,
			];
		}

		$commission = Money::fromRub($p['ppvz_sales_commission'] ?? 0);
		if ($commission !== 0) {
			$records[] = [
				'type' => 'expense', 'external_id' => "rrd:{$rrd}:commission", 'date' => $date, 'listing' => $nm,
				'expense_type' => 'commission', 'amount' => $commission, 'sale_ref' => $srid,
				'comment' => "Отчёт {$p['realizationreport_id']}, строка {$rrd}",
			];
		}
		$delivery = Money::fromRub($p['delivery_rub'] ?? 0);
		if ($delivery !== 0) {
			$records[] = [
				'type' => 'expense', 'external_id' => "rrd:{$rrd}:logistics", 'date' => $date, 'listing' => $nm,
				'expense_type' => 'logistics', 'amount' => $delivery, 'sale_ref' => $srid,
				'comment' => "{$op} · отчёт {$p['realizationreport_id']}, строка {$rrd}",
			];
		}
		return $records;
	}

	public function expected(Transport $t, string $from, string $to): array
	{
		$s = $t->call('report:summary', ['dateFrom' => $from, 'dateTo' => $to]);
		return [
			'revenue'    => Money::fromRub($s['retail_amount'] ?? 0),
			'commission' => Money::fromRub($s['sales_commission'] ?? 0),
			'logistics'  => Money::fromRub($s['delivery_rub'] ?? 0),
			'rows'       => (int) ($s['rows'] ?? 0),
		];
	}
}
