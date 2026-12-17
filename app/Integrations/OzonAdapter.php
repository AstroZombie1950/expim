<?php
declare(strict_types=1);

namespace Expim\Integrations;

use Expim\Money;

/**
 * Ozon: финансовые транзакции из Seller API и расходы на рекламу
 * из Performance API.
 *
 * Одна транзакция «Доставка покупателю» несёт сразу всё по отправлению:
 * начисление за продажу, комиссию и услуги логистики. Адаптер раскладывает
 * её на продажу и два расхода, привязанных к этой продаже.
 */
final class OzonAdapter implements Adapter
{
	/** Услуги Ozon, которые относим к логистике. Неизвестные услуги уходят в «Прочее», а не теряются. */
	private const LOGISTICS = [
		'MarketplaceServiceItemDirectFlowLogistic',
		'MarketplaceServiceItemDelivToCustomer',
		'MarketplaceServiceItemDropoffFF',
		'MarketplaceServiceItemDropoffPVZ',
		'MarketplaceServiceItemDropoffSC',
		'MarketplaceServiceItemFulfillment',
		'MarketplaceServiceItemPickup',
		'MarketplaceServiceItemReturnFlowLogistic',
		'MarketplaceServiceItemRedistributionLastMileCourier',
	];

	/** @param bool $withAds есть ли ключ Performance API: без него рекламу не забрать */
	public function __construct(private readonly bool $withAds = true)
	{
	}

	public function marketplace(): string
	{
		return 'ozon';
	}

	public function fetch(Transport $t, string $from, string $to): array
	{
		$out = [];

		// Транзакции — постранично, пока площадка не скажет, что страниц больше нет.
		$page = 1;
		do {
			$resp = $t->call('/v3/finance/transaction/list', [
				'filter' => [
					'date' => ['from' => "{$from}T00:00:00.000Z", 'to' => "{$to}T23:59:59.999Z"],
					'transaction_type' => 'all',
				],
				'page' => $page,
				'page_size' => 1000,
			]);
			$ops = $resp['result']['operations'] ?? [];
			foreach ($ops as $op) {
				$date = substr((string) $op['operation_date'], 0, 10);
				if ($date < $from || $date > $to) {
					continue;
				}
				$out[] = [
					'kind' => 'transaction',
					'external_id' => (string) $op['operation_id'],
					'op_date' => $date,
					'payload' => $op,
				];
			}
			$pages = (int) ($resp['result']['page_count'] ?? 1);
			$page++;
		} while ($ops && $page <= $pages);

		// Реклама: дата в отчёте Performance — ДД.ММ.ГГГГ.
		$ads = $this->withAds ? $t->call('performance:/statistics/expense', ['dateFrom' => $from, 'dateTo' => $to]) : [];
		foreach ($ads['rows'] ?? [] as $row) {
			$date = self::ruDate((string) $row['date']);
			if ($date < $from || $date > $to) {
				continue;
			}
			$out[] = [
				'kind' => 'ad_spend',
				'external_id' => "{$row['campaignId']}:{$row['sku']}:{$date}",
				'op_date' => $date,
				'payload' => $row,
			];
		}
		return $out;
	}

	public function records(string $kind, array $p): array
	{
		if ($kind === 'ad_spend') {
			$amount = Money::fromRub((string) $p['moneySpent']);
			if ($amount === 0) {
				return [];
			}
			return [[
				'type' => 'expense',
				'external_id' => 'ad:' . $p['campaignId'] . ':' . $p['sku'] . ':' . self::ruDate((string) $p['date']),
				'date' => self::ruDate((string) $p['date']),
				'listing' => (string) $p['sku'],
				'expense_type' => 'advertising',
				'amount' => $amount,
				'sale_ref' => null,
				'link_same_day' => true,
				'comment' => 'Кампания «' . ($p['title'] ?? $p['campaignId']) . '»',
			]];
		}

		// Транзакция
		$date = substr((string) $p['operation_date'], 0, 10);
		$posting = (string) ($p['posting']['posting_number'] ?? '');
		$items = $p['items'] ?? [];
		$opId = (string) $p['operation_id'];
		$records = [];

		if ($p['operation_type'] === 'OperationAgentDeliveredToCustomer' && $items) {
			// В items каждая штука — отдельной строкой. Считаем штуки по SKU.
			$bySku = [];
			foreach ($items as $it) {
				$bySku[(string) $it['sku']] = ($bySku[(string) $it['sku']] ?? 0) + 1;
			}
			$qty = count($items);
			$revenue = Money::fromRub($p['accruals_for_sale']);
			$i = 0;
			foreach ($bySku as $sku => $n) {
				// Отправление с несколькими товарами делим на продажи по SKU,
				// выручку — пропорционально штукам.
				$ext = count($bySku) > 1 ? "{$posting}#" . (++$i) : $posting;
				$records[] = [
					'type' => 'sale',
					'external_id' => $ext,
					'date' => $date,
					'listing' => $sku,
					'qty' => $n,
					'unit_price' => intdiv($revenue, $qty),
				];
			}
			$firstSku = (string) array_key_first($bySku);
			$commission = -Money::fromRub($p['sale_commission']);
			if ($commission !== 0) {
				$records[] = [
					'type' => 'expense', 'external_id' => "op:{$opId}:commission", 'date' => $date,
					'listing' => $firstSku, 'expense_type' => 'commission', 'amount' => $commission,
					'sale_ref' => count($bySku) > 1 ? "{$posting}#1" : $posting,
					'comment' => "Отправление {$posting}",
				];
			}
		}

		// Услуги: логистика или прочее. Знак у Ozon отрицательный — расход.
		$logistics = 0;
		$other = 0;
		foreach ($p['services'] ?? [] as $svc) {
			$v = -Money::fromRub($svc['price']);
			in_array($svc['name'], self::LOGISTICS, true) ? $logistics += $v : $other += $v;
		}
		$firstSku = $items ? (string) $items[0]['sku'] : null;
		$saleRef = $posting !== '' ? $posting : null;
		if ($logistics !== 0) {
			$records[] = [
				'type' => 'expense', 'external_id' => "op:{$opId}:logistics", 'date' => $date,
				'listing' => $firstSku, 'expense_type' => 'logistics', 'amount' => $logistics,
				'sale_ref' => $saleRef, 'comment' => "Отправление {$posting}",
			];
		}
		if ($other !== 0) {
			$records[] = [
				'type' => 'expense', 'external_id' => "op:{$opId}:other", 'date' => $date,
				'listing' => $firstSku, 'expense_type' => 'other', 'amount' => $other,
				'sale_ref' => $saleRef, 'comment' => ($p['operation_type_name'] ?? 'Услуги Ozon') . ($posting ? " · {$posting}" : ''),
			];
		}
		return $records;
	}

	public function expected(Transport $t, string $from, string $to): array
	{
		$r = $t->call('/v3/finance/transaction/totals', [
			'date' => ['from' => "{$from}T00:00:00.000Z", 'to' => "{$to}T23:59:59.999Z"],
			'transaction_type' => 'all',
		])['result'] ?? [];
		return [
			'revenue'    => Money::fromRub($r['accruals_for_sale'] ?? 0),
			'commission' => -Money::fromRub($r['sale_commission'] ?? 0),
			'logistics'  => -Money::fromRub($r['processing_and_delivery'] ?? 0),
		];
	}

	private static function ruDate(string $d): string
	{
		return preg_match('/^(\d{2})\.(\d{2})\.(\d{4})$/', $d, $m) ? "{$m[3]}-{$m[2]}-{$m[1]}" : substr($d, 0, 10);
	}
}
