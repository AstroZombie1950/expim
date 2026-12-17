<?php
declare(strict_types=1);

namespace Expim;

use Expim\Integrations\Importer;
use Expim\Integrations\MockTransport;
use Expim\Integrations\OzonAdapter;
use Expim\Integrations\WbAdapter;

/** Подключения: ключи API и синхронизация с площадками. */
final class Connections
{
	public const PROVIDERS = [
		'ozon_seller' => ['name' => 'Ozon Seller API', 'marketplace' => 'ozon', 'client' => true,
			'purpose' => 'Продажи, комиссии и логистика', 'where' => 'Кабинет Ozon → Настройки → Seller API'],
		'ozon_performance' => ['name' => 'Ozon Performance API', 'marketplace' => 'ozon', 'client' => true,
			'purpose' => 'Расходы на рекламу', 'where' => 'Кабинет Ozon → Настройки → API-ключи → Performance API'],
		'wb' => ['name' => 'Wildberries API', 'marketplace' => 'wb', 'client' => false,
			'purpose' => 'Отчёт о реализации и реклама', 'where' => 'Кабинет WB → Настройки → Доступ к API'],
		'openai' => ['name' => 'OpenAI API', 'marketplace' => null, 'client' => false,
			'purpose' => 'ИИ-ассистент', 'where' => 'platform.openai.com → API keys'],
	];

	public function __construct(private readonly Db $db, private readonly ?int $userId = null)
	{
	}

	public function list(): array
	{
		$rows = [];
		foreach ($this->db->all('SELECT * FROM api_credentials') as $r) {
			$rows[$r['provider']] = $r;
		}
		$out = [];
		foreach (self::PROVIDERS as $code => $p) {
			$r = $rows[$code] ?? null;
			$out[] = [
				'provider' => $code,
				'name' => $p['name'],
				'marketplace' => $p['marketplace'],
				'purpose' => $p['purpose'],
				'where' => $p['where'],
				'needs_client_id' => $p['client'],
				'status' => $r['status'] ?? 'empty',
				'client_id' => $r['client_id'] ?? null,
				'mask' => $r['secret_mask'] ?? null,
				'details' => isset($r['details']) ? json_decode((string) $r['details'], true) : null,
				'checked_at' => $r['checked_at'] ?? null,
			];
		}
		return $out;
	}

	/** Проверить и сохранить ключ. Невалидный ключ не сохраняется. */
	public function save(string $provider, string $clientId, string $secret): array
	{
		if (!isset(self::PROVIDERS[$provider])) {
			throw new ValidationError('Неизвестное подключение', [], 404);
		}
		$check = match ($provider) {
			'ozon_seller' => KeyValidator::ozonSeller($clientId, $secret),
			'ozon_performance' => KeyValidator::ozonPerformance($clientId, $secret),
			'wb' => KeyValidator::wb($secret),
			'openai' => Assistant::checkKey($secret),
		};
		if ($check['status'] === 'invalid') {
			throw new ValidationError($check['message'], $check['fields'] ?? []);
		}
		$secret = trim(preg_replace('/^Bearer\s+/i', '', trim($secret)) ?? '');
		$details = ($check['details'] ?? []) + ['notes' => $check['notes'], 'message' => $check['message']];
		$this->store($provider, self::PROVIDERS[$provider]['client'] ? trim($clientId) : null, $secret, $check['status'], $details);
		$this->audit('key.save', self::PROVIDERS[$provider]['name']);

		if ($provider === 'openai' && !empty($details['models'])) {
			$cur = $this->setting('assistant_model');
			if ($cur === null || !in_array($cur, $details['models'], true)) {
				$this->setSetting('assistant_model', $details['models'][0]);
			}
		}
		return $check;
	}

	public function store(string $provider, ?string $clientId, string $secret, string $status, array $details): void
	{
		$this->db->run(
			'INSERT INTO api_credentials (provider, client_id, secret_enc, secret_mask, status, details, checked_at, updated_at)
			 VALUES (:p, :c, :s, :m, :st, :d, datetime(\'now\'), datetime(\'now\'))
			 ON CONFLICT(provider) DO UPDATE SET client_id = excluded.client_id, secret_enc = excluded.secret_enc,
			   secret_mask = excluded.secret_mask, status = excluded.status, details = excluded.details,
			   checked_at = excluded.checked_at, updated_at = excluded.updated_at',
			['p' => $provider, 'c' => $clientId, 's' => Crypto::encrypt($secret), 'm' => Crypto::mask($secret),
				'st' => $status, 'd' => json_encode($details, JSON_UNESCAPED_UNICODE)],
		);
	}

	public function delete(string $provider): void
	{
		$this->db->run('DELETE FROM api_credentials WHERE provider = ?', [$provider]);
		$this->audit('key.delete', self::PROVIDERS[$provider]['name'] ?? $provider);
	}

	public function secret(string $provider): ?string
	{
		$enc = $this->db->value('SELECT secret_enc FROM api_credentials WHERE provider = ? AND status <> ?', [$provider, 'invalid']);
		return $enc ? Crypto::decrypt((string) $enc) : null;
	}

	public function hasKey(string $provider): bool
	{
		return (bool) $this->db->value("SELECT 1 FROM api_credentials WHERE provider = ? AND status IN ('valid', 'warning')", [$provider]);
	}

	/** Пример ключа для демо: правильная структура, но к кабинету не подойдёт. */
	public static function sample(string $provider): array
	{
		return match ($provider) {
			'ozon_seller' => KeyValidator::sampleOzon(),
			'ozon_performance' => KeyValidator::sampleOzonPerformance(),
			'wb' => ['client_id' => '', 'secret' => KeyValidator::sampleWbToken()],
			default => throw new ValidationError('Для этого подключения примера нет', [], 404),
		};
	}

	// ─────────────────────────── Синхронизация ───────────────────────────

	public function sync(string $mp): array
	{
		$need = $mp === 'ozon' ? 'ozon_seller' : 'wb';
		if (!$this->hasKey($need)) {
			throw new ValidationError('Сначала подключите ' . self::PROVIDERS[$need]['name'], [], 409);
		}
		$version = (int) ($this->setting("mock_version_{$mp}") ?? 1);
		$adapter = $mp === 'ozon' ? new OzonAdapter($this->hasKey('ozon_performance')) : new WbAdapter();
		$from = (string) ($this->setting('sync_from') ?? Workspace::SYNC_FROM);
		$res = (new Importer($this->db))->sync($adapter, new MockTransport($mp, $version), $from, Workspace::syncTo());
		$this->audit('sync.' . $mp, $res['message']);
		return $res;
	}

	/** Площадки пересчитали прошлый период: тестовый контур переходит на версию 2. */
	public function simulateRetro(): void
	{
		$this->setSetting('mock_version_ozon', '2');
		$this->setSetting('mock_version_wb', '2');
		$this->audit('sync.simulate', 'Тестовый контур: площадки пересчитали данные за прошлый период');
	}

	public function state(): array
	{
		$runs = $this->db->all('SELECT * FROM sync_runs ORDER BY id DESC LIMIT 20');
		foreach ($runs as &$r) {
			$r['reconcile'] = $r['reconcile'] ? json_decode((string) $r['reconcile'], true) : null;
		}
		unset($r);
		$unmapped = $this->db->all(
			"SELECT marketplace, COUNT(*) AS n, GROUP_CONCAT(DISTINCT status_note) AS notes
			 FROM raw_operations WHERE status = 'unmapped' GROUP BY marketplace");
		return [
			'runs' => $runs,
			'mock' => [
				'ozon' => (int) ($this->setting('mock_version_ozon') ?? 1),
				'wb' => (int) ($this->setting('mock_version_wb') ?? 1),
			],
			'period' => ['from' => $this->setting('sync_from') ?? Workspace::SYNC_FROM, 'to' => Workspace::syncTo()],
			'raw' => $this->db->all('SELECT marketplace, kind, COUNT(*) AS n FROM raw_operations GROUP BY marketplace, kind'),
			'unmapped' => $unmapped,
		];
	}

	public function setting(string $key): ?string
	{
		$v = $this->db->value('SELECT value FROM settings WHERE key = ?', [$key]);
		return $v === null ? null : (string) $v;
	}

	public function setSetting(string $key, ?string $value): void
	{
		$this->db->run('INSERT INTO settings (key, value) VALUES (?, ?) ON CONFLICT(key) DO UPDATE SET value = excluded.value', [$key, $value]);
	}

	private function audit(string $action, string $details): void
	{
		$this->db->insert('audit_log', ['user_id' => $this->userId, 'action' => $action, 'details' => $details]);
	}
}
