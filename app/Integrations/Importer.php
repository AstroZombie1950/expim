<?php
declare(strict_types=1);

namespace Expim\Integrations;

use Expim\Db;
use Expim\Format;
use Expim\Inventory;
use Throwable;

/**
 * Загрузка операций площадки: сырые данные → модель → пересчёт FIFO → сверка.
 *
 * Повторная загрузка безопасна. Каждая сырая операция хранится с ключом
 * (площадка, вид, внешний ID) и хэшем содержимого:
 *   - новой операции нет в базе — создаём её записи;
 *   - хэш совпал — ничего не делаем;
 *   - хэш другой — площадка изменила операцию задним числом: обновляем
 *     её записи, удаляем исчезнувшие и пересчитываем затронутые товары.
 * Записи модели (продажи, расходы) тоже ищутся по внешнему ID, поэтому
 * дубль не появится, даже если одну операцию привезут из двух разных отчётов.
 */
final class Importer
{
	public function __construct(private readonly Db $db)
	{
	}

	public function sync(Adapter $adapter, Transport $t, string $from, string $to): array
	{
		$mp = $adapter->marketplace();
		$runId = $this->db->insert('sync_runs', [
			'marketplace' => $mp, 'period_from' => $from, 'period_to' => $to,
		]);

		try {
			$raw = $adapter->fetch($t, $from, $to);
			$stats = $this->db->tx(fn(): array => $this->apply($adapter, $raw, $runId));
			$check = $this->reconcile($adapter, $t, $from, $to, count($raw));

			$status = $check['ok'] ? 'ok' : 'warning';
			if ($stats['unmapped'] > 0) {
				$status = 'warning';
			}
			$message = $this->message($stats, $check);
			$this->db->update('sync_runs', [
				'finished_at'   => gmdate('Y-m-d H:i:s'),
				'status'        => $status,
				'rows_received' => count($raw),
				'rows_new'      => $stats['new'],
				'rows_changed'  => $stats['changed'],
				'rows_same'     => $stats['same'],
				'rows_unmapped' => $stats['unmapped'],
				'recalc_from'   => $stats['recalc_from'],
				'reconcile'     => json_encode($check, JSON_UNESCAPED_UNICODE),
				'message'       => $message,
			], $runId);

			return ['run_id' => $runId, 'status' => $status, 'received' => count($raw)]
				+ $stats + ['reconcile' => $check, 'message' => $message];
		} catch (Throwable $e) {
			$this->db->update('sync_runs', [
				'finished_at' => gmdate('Y-m-d H:i:s'),
				'status'      => 'error',
				'message'     => $e->getMessage(),
			], $runId);
			throw $e;
		}
	}

	private function apply(Adapter $adapter, array $raw, int $runId): array
	{
		$mp = $adapter->marketplace();
		$stats = ['new' => 0, 'changed' => 0, 'same' => 0, 'unmapped' => 0, 'recalc_from' => null, 'products' => []];
		$pending = [];   // [raw_id, records, is_change]

		foreach ($raw as $op) {
			$hash = sha1(self::canonical($op['payload']));
			$row = $this->db->one(
				'SELECT id, payload_hash, status FROM raw_operations WHERE marketplace = ? AND kind = ? AND external_id = ?',
				[$mp, $op['kind'], $op['external_id']],
			);
			if ($row && $row['payload_hash'] === $hash && $row['status'] === 'ok') {
				$stats['same']++;
				continue;
			}

			$records = $adapter->records($op['kind'], $op['payload']);
			$missing = [];
			foreach ($records as &$r) {
				$r['product_id'] = null;
				if (($r['listing'] ?? null) !== null) {
					$pid = $this->db->value(
						'SELECT product_id FROM product_listings WHERE marketplace = ? AND external_id = ?',
						[$mp, $r['listing']],
					);
					if ($pid === null && $r['type'] !== 'expense') {
						$missing[] = $r['listing'];
					}
					$r['product_id'] = $pid === null ? null : (int) $pid;
				}
			}
			unset($r);

			$status = $missing ? 'unmapped' : 'ok';
			$note = $missing ? 'Не сопоставлен с товаром: ' . implode(', ', array_unique($missing)) : null;
			$data = [
				'op_date' => $op['op_date'], 'payload' => json_encode($op['payload'], JSON_UNESCAPED_UNICODE),
				'payload_hash' => $hash, 'status' => $status, 'status_note' => $note,
				'changed_at' => gmdate('Y-m-d H:i:s'), 'sync_run_id' => $runId,
			];

			if ($row) {
				$this->db->update('raw_operations', $data, (int) $row['id']);
				$rawId = (int) $row['id'];
				$isChange = $row['payload_hash'] !== $hash;
				$isChange ? $stats['changed']++ : $stats['new']++;   // повтор «несопоставленной» = впервые в модели
			} else {
				$rawId = $this->db->insert('raw_operations', $data + [
					'marketplace' => $mp, 'kind' => $op['kind'], 'external_id' => $op['external_id'],
				]);
				$isChange = false;
				$stats['new']++;
			}

			if ($missing) {
				$stats['unmapped']++;
				continue;
			}
			$pending[] = [$rawId, $records, $isChange];
		}

		// Сначала продажи — на них ссылаются расходы и возвраты.
		$order = ['sale' => 0, 'return' => 1, 'expense' => 2];
		$flat = [];
		foreach ($pending as [$rawId, $records]) {
			foreach ($records as $r) {
				$flat[] = $r + ['raw_id' => $rawId];
			}
		}
		usort($flat, static fn(array $a, array $b): int => $order[$a['type']] <=> $order[$b['type']]);

		$touch = function (?int $productId, string $date) use (&$stats): void {
			if ($productId !== null) {
				$stats['products'][$productId] = true;
			}
			if ($stats['recalc_from'] === null || $date < $stats['recalc_from']) {
				$stats['recalc_from'] = $date;
			}
		};

		$keep = [];   // raw_id => [table => [external_id...]] — что осталось у операции после правки
		foreach ($flat as $r) {
			$keep[$r['raw_id']][$r['type']][] = $r['external_id'];
			match ($r['type']) {
				'sale'    => $this->upsertSale($mp, $r, $touch),
				'return'  => $this->upsertReturn($mp, $r, $touch),
				'expense' => $this->upsertExpense($mp, $r, $touch),
			};
		}

		// Площадка убрала строку из изменённой операции — убираем и у нас.
		foreach ($pending as [$rawId, , $isChange]) {
			if (!$isChange) {
				continue;
			}
			foreach (['sales' => 'sale', 'expenses' => 'expense'] as $table => $type) {
				$left = $keep[$rawId][$type] ?? [];
				$gone = $this->db->all(
					"SELECT id, external_id, product_id, " . ($table === 'sales' ? 'sale_date' : 'exp_date') . " AS d
					 FROM {$table} WHERE raw_id = ?",
					[$rawId],
				);
				foreach ($gone as $g) {
					if (!in_array($g['external_id'], $left, true)) {
						$this->db->run("DELETE FROM {$table} WHERE id = ?", [$g['id']]);
						$touch($g['product_id'] === null ? null : (int) $g['product_id'], (string) $g['d']);
					}
				}
			}
		}

		$inv = new Inventory($this->db);
		foreach (array_keys($stats['products']) as $pid) {
			$inv->recalc((int) $pid);
		}
		$stats['products'] = count($stats['products']);
		return $stats;
	}

	private function upsertSale(string $mp, array $r, callable $touch): void
	{
		$old = $this->db->one('SELECT id, product_id, sale_date FROM sales WHERE marketplace = ? AND external_id = ?', [$mp, $r['external_id']]);
		$data = [
			'sale_date' => $r['date'], 'marketplace' => $mp, 'product_id' => $r['product_id'],
			'qty' => $r['qty'], 'unit_price' => $r['unit_price'], 'source' => $mp,
			'external_id' => $r['external_id'], 'raw_id' => $r['raw_id'], 'updated_at' => gmdate('Y-m-d H:i:s'),
		];
		if ($old) {
			$this->db->update('sales', $data, (int) $old['id']);
			$touch((int) $old['product_id'], (string) $old['sale_date']);
		} else {
			$this->db->insert('sales', $data);
		}
		$touch($r['product_id'], $r['date']);
	}

	private function upsertReturn(string $mp, array $r, callable $touch): void
	{
		$sale = $this->db->one('SELECT id, product_id FROM sales WHERE marketplace = ? AND external_id = ?', [$mp, $r['sale_ref']]);
		if (!$sale) {
			return;   // продажа вне периода загрузки — подтянется при загрузке её периода
		}
		$old = $this->db->value('SELECT id FROM returns WHERE source = ? AND external_id = ?', [$mp, $r['external_id']]);
		$data = ['return_date' => $r['date'], 'sale_id' => (int) $sale['id'], 'qty' => $r['qty'], 'source' => $mp, 'external_id' => $r['external_id']];
		$old ? $this->db->update('returns', $data, (int) $old) : $this->db->insert('returns', $data);
		$touch((int) $sale['product_id'], $r['date']);
	}

	private function upsertExpense(string $mp, array $r, callable $touch): void
	{
		$saleId = null;
		if (!empty($r['sale_ref'])) {
			$saleId = $this->db->value('SELECT id FROM sales WHERE marketplace = ? AND external_id = ?', [$mp, $r['sale_ref']]);
		} elseif (!empty($r['link_same_day']) && $r['product_id'] !== null) {
			// Реклама приходит по товару и дню. Если в этот день у товара на площадке
			// ровно одна продажа — расход относим к ней (условие задания: расходы
			// относятся к указанным продажам). Иначе — к товару без конкретной продажи.
			$ids = $this->db->all(
				'SELECT id FROM sales WHERE marketplace = ? AND product_id = ? AND sale_date = ?',
				[$mp, $r['product_id'], $r['date']],
			);
			$saleId = count($ids) === 1 ? $ids[0]['id'] : null;
		}
		$data = [
			'exp_date' => $r['date'], 'marketplace' => $mp, 'product_id' => $r['product_id'],
			'sale_id' => $saleId === null ? null : (int) $saleId, 'type' => $r['expense_type'],
			'amount' => $r['amount'], 'comment' => $r['comment'] ?? null, 'source' => $mp,
			'external_id' => $r['external_id'], 'raw_id' => $r['raw_id'], 'updated_at' => gmdate('Y-m-d H:i:s'),
		];
		$old = $this->db->value('SELECT id FROM expenses WHERE marketplace = ? AND external_id = ?', [$mp, $r['external_id']]);
		$old ? $this->db->update('expenses', $data, (int) $old) : $this->db->insert('expenses', $data);
		$touch($r['product_id'], $r['date']);
	}

	/**
	 * Сверка полноты: контрольные суммы площадки против того, что легло
	 * в нашу базу из её данных за тот же период. Расхождение не роняет
	 * загрузку, а помечает её предупреждением — человек должен увидеть.
	 */
	private function reconcile(Adapter $adapter, Transport $t, string $from, string $to, int $received): array
	{
		$mp = $adapter->marketplace();
		$expected = $adapter->expected($t, $from, $to);
		$p = ['mp' => $mp, 'from' => $from, 'to' => $to];
		$actual = [
			'revenue' => (int) $this->db->value(
				'SELECT COALESCE(SUM(qty * unit_price), 0) FROM sales
				 WHERE source = :mp AND sale_date BETWEEN :from AND :to', $p),
			'commission' => (int) $this->db->value(
				"SELECT COALESCE(SUM(amount), 0) FROM expenses
				 WHERE source = :mp AND type = 'commission' AND exp_date BETWEEN :from AND :to", $p),
			'logistics' => (int) $this->db->value(
				"SELECT COALESCE(SUM(amount), 0) FROM expenses
				 WHERE source = :mp AND type = 'logistics' AND exp_date BETWEEN :from AND :to", $p),
		];
		if (isset($expected['rows'])) {
			$actual['rows'] = (int) $this->db->value(
				"SELECT COUNT(*) FROM raw_operations WHERE marketplace = :mp AND kind = 'realization'
				 AND op_date BETWEEN :from AND :to", $p);
		}

		$lines = [];
		$ok = true;
		foreach ($expected as $k => $exp) {
			$act = $actual[$k] ?? 0;
			$diff = $act - $exp;
			$ok = $ok && $diff === 0;
			$lines[] = ['key' => $k, 'expected' => $exp, 'actual' => $act, 'diff' => $diff];
		}
		return ['ok' => $ok, 'lines' => $lines, 'received' => $received];
	}

	private function message(array $s, array $check): string
	{
		$parts = [];
		$parts[] = $s['new'] ? "новых операций: {$s['new']}" : 'новых операций нет';
		if ($s['changed']) {
			$parts[] = "изменено задним числом: {$s['changed']}";
		}
		if ($s['same']) {
			$parts[] = "без изменений: {$s['same']}";
		}
		if ($s['unmapped']) {
			$parts[] = "не сопоставлено с товарами: {$s['unmapped']}";
		}
		if ($s['recalc_from']) {
			$parts[] = 'FIFO пересчитан с ' . Format::date($s['recalc_from']);
		}
		$parts[] = $check['ok'] ? 'сверка с итогами площадки сошлась' : 'сверка с итогами площадки НЕ сошлась';
		return mb_strtoupper(mb_substr($parts[0], 0, 1)) . mb_substr(implode(', ', $parts), 1);
	}

	/** JSON с отсортированными ключами: одинаковые данные → одинаковый хэш, порядок полей не важен. */
	public static function canonical(mixed $v): string
	{
		$sort = static function (mixed $x) use (&$sort): mixed {
			if (!is_array($x)) {
				return $x;
			}
			if (!array_is_list($x)) {
				ksort($x);
			}
			return array_map($sort, $x);
		};
		return json_encode($sort($v), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
	}
}
