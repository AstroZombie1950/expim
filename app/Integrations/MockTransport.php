<?php
declare(strict_types=1);

namespace Expim\Integrations;

use RuntimeException;

/**
 * Тестовый контур: ответы методов лежат файлами в mock/{площадка}/v{N}/.
 * Версия 2 — состояние площадки после перерасчёта задним числом; файлов,
 * которых в ней нет, берутся из версии 1. Подробности — mock/README.md.
 */
final class MockTransport implements Transport
{
	private const FILES = [
		'ozon' => [
			'/v3/finance/transaction/list'   => 'transactions.json',
			'/v3/finance/transaction/totals' => 'totals.json',
			'performance:/statistics/expense' => 'ad_spend.json',
		],
		'wb' => [
			'/api/v5/supplier/reportDetailByPeriod' => 'report.json',
			'report:summary'                        => 'report_summary.json',
			'/adv/v1/upd'                           => 'adv_upd.json',
			'/adv/v1/promotion/adverts'             => 'adv_adverts.json',
		],
	];

	public function __construct(
		private readonly string $marketplace,
		private readonly int $version = 1,
		private readonly string $root = EXPIM_ROOT . '/mock',
	) {
	}

	public function call(string $method, array $params = []): mixed
	{
		$file = self::FILES[$this->marketplace][$method]
			?? throw new RuntimeException("Тестовый контур {$this->marketplace}: метод {$method} не описан");

		// Постраничные методы: в тестовом контуре всё помещается на первую страницу.
		if (($params['page'] ?? 1) > 1) {
			return $method === '/v3/finance/transaction/list'
				? ['result' => ['operations' => [], 'page_count' => 1, 'row_count' => 0]]
				: [];
		}

		for ($v = $this->version; $v >= 1; $v--) {
			$path = "{$this->root}/{$this->marketplace}/v{$v}/{$file}";
			if (is_file($path)) {
				return json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
			}
		}
		throw new RuntimeException("Тестовый контур {$this->marketplace}: нет файла {$file}");
	}
}
