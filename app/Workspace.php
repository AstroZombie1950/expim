<?php
declare(strict_types=1);

namespace Expim;

use Expim\Integrations\Importer;
use Expim\Integrations\MockTransport;
use Expim\Integrations\OzonAdapter;
use Expim\Integrations\WbAdapter;
use RuntimeException;

/**
 * Песочницы демо-версии.
 *
 * Прототип открыт всем, у кого есть ссылка, поэтому каждый гость работает
 * в своей копии базы: его продажи, пароль и ключи видит только он, и один
 * проверяющий не ломает данные другому. Копия делается с эталонной базы
 * (template.sqlite), которая сама собирается из схемы, справочников
 * и тестового контура площадок — тем же кодом импорта, что работал бы
 * с настоящим API.
 *
 * В рабочей системе этого класса нет: там одна база компании.
 */
final class Workspace
{
	public const COOKIE = 'expim_ws';
	public const DEMO_LOGIN = 'admin';
	public const DEMO_PASSWORD = 'expim2026';
	public const SYNC_FROM = '2026-11-01';

	private const TTL_DAYS = 14;
	private const MAX_SANDBOXES = 300;

	public static function dir(): string
	{
		return EXPIM_DATA . '/ws';
	}

	public static function isValidId(string $id): bool
	{
		return (bool) preg_match('/^[a-f0-9]{32}$/', $id);
	}

	public static function path(string $id): string
	{
		return self::dir() . "/{$id}.sqlite";
	}

	public static function exists(string $id): bool
	{
		return self::isValidId($id) && is_file(self::path($id));
	}

	public static function open(string $id): Db
	{
		if (!self::exists($id)) {
			throw new RuntimeException('Песочница не найдена');
		}
		return new Db(self::path($id));
	}

	/** Новая песочница — копия эталона. */
	public static function create(): string
	{
		self::ensureTemplate();
		self::cleanup();
		$id = bin2hex(random_bytes(16));
		if (!copy(self::templatePath(), self::path($id))) {
			throw new RuntimeException('Не удалось создать песочницу');
		}
		return $id;
	}

	/** Песочница собрана со старой версии схемы или данных — её пора пересоздать. */
	public static function isOutdated(Db $db): bool
	{
		$v = $db->value("SELECT value FROM settings WHERE key = 'template_version'");
		return $v !== self::version();
	}

	public static function templatePath(): string
	{
		return EXPIM_DATA . '/template.sqlite';
	}

	/**
	 * Версия эталона — хэш всего, из чего он собирается. Поменялась схема,
	 * справочник или ответы тестового контура — эталон пересобирается сам,
	 * при выкладке ничего не нужно удалять руками.
	 */
	public static function version(): string
	{
		static $v = null;
		if ($v !== null) {
			return $v;
		}
		$files = array_merge(
			[EXPIM_ROOT . '/sql/schema.sql', __FILE__, __DIR__ . '/Fifo.php', __DIR__ . '/Inventory.php', __DIR__ . '/Money.php', __DIR__ . '/KeyValidator.php', __DIR__ . '/Connections.php'],
			glob(EXPIM_ROOT . '/seed/*.json') ?: [],
			glob(EXPIM_ROOT . '/mock/*/v*/*.json') ?: [],
			glob(__DIR__ . '/Integrations/*.php') ?: [],
		);
		sort($files);
		$h = hash_init('sha1');
		foreach ($files as $f) {
			hash_update($h, basename($f) . "\0" . file_get_contents($f));
		}
		return $v = substr(hash_final($h), 0, 16);
	}

	public static function ensureTemplate(): void
	{
		$path = self::templatePath();
		if (is_file($path) && self::templateVersion($path) === self::version()) {
			return;
		}
		if (!is_dir(self::dir()) && !mkdir(self::dir(), 0775, true) && !is_dir(self::dir())) {
			throw new RuntimeException('Нет доступа к папке data/');
		}

		// Сборку ведёт один процесс, остальные ждут на блокировке.
		$lock = fopen(EXPIM_DATA . '/template.lock', 'c');
		flock($lock, LOCK_EX);
		try {
			if (is_file($path) && self::templateVersion($path) === self::version()) {
				return;
			}
			$tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
			try {
				self::build($tmp);
			} catch (\Throwable $e) {
				// недостроенный эталон не оставляем: иначе каждая попытка копит по файлу
				if (is_file($tmp)) {
					unlink($tmp);
				}
				throw $e;
			}
			rename($tmp, $path);
		} finally {
			flock($lock, LOCK_UN);
			fclose($lock);
		}
	}

	private static function templateVersion(string $path): ?string
	{
		try {
			$db = new Db($path);
			$v = $db->value("SELECT value FROM settings WHERE key = 'template_version'");
			return is_string($v) ? $v : null;
		} catch (\Throwable) {
			return null;
		}
	}

	/** Собрать базу с демо-данными по указанному пути. Используется и тестами. */
	public static function build(string $path): Db
	{
		if (is_file($path)) {
			unlink($path);
		}
		$db = new Db($path);
		$db->pdo->exec((string) file_get_contents(EXPIM_ROOT . '/sql/schema.sql'));

		$db->tx(function () use ($db): void {
			$catalog = json_decode((string) file_get_contents(EXPIM_ROOT . '/seed/catalog.json'), true, 512, JSON_THROW_ON_ERROR);
			$ids = [];
			foreach ($catalog['products'] as $p) {
				$ids[$p['sku']] = $db->insert('products', ['sku' => $p['sku'], 'name' => $p['name']]);
				foreach ($p['listings'] as $l) {
					$db->insert('product_listings', [
						'product_id' => $ids[$p['sku']], 'marketplace' => $l['marketplace'],
						'external_id' => $l['external_id'], 'offer_id' => $l['offer_id'] ?? null,
					]);
				}
			}

			$purchases = json_decode((string) file_get_contents(EXPIM_ROOT . '/seed/purchases.json'), true, 512, JSON_THROW_ON_ERROR);
			foreach ($purchases['purchases'] as $p) {
				$db->insert('purchases', [
					'order_date' => $p['order_date'], 'doc_date' => $p['doc_date'] ?? null,
					'product_id' => $ids[$p['sku']], 'qty' => $p['qty'],
					'unit_cost' => Money::fromRub($p['unit_cost']), 'supplier' => $p['supplier'] ?? null,
				]);
			}

			$db->insert('users', [
				'login' => self::DEMO_LOGIN,
				'password_hash' => password_hash(self::DEMO_PASSWORD, PASSWORD_DEFAULT),
				'name' => 'Иван Петров',
				'email' => 'owner@example.com',
				'position' => 'Собственник',
				'avatar_color' => 'indigo',
			]);

			foreach ([
				'template_version' => self::version(),
				'company_name' => 'Демо-компания',
				'mock_version_ozon' => '1',
				'mock_version_wb' => '1',
				'sync_from' => self::SYNC_FROM,
			] as $k => $v) {
				$db->insert('settings', ['key' => $k, 'value' => $v]);
			}
		});

		// Демо-ключи площадок: структура настоящая, к кабинетам не подойдут.
		// Без них не работала бы кнопка «Синхронизировать» — как и в жизни.
		$conn = new Connections($db);
		foreach (['ozon_seller', 'ozon_performance', 'wb'] as $provider) {
			$k = Connections::sample($provider);
			$check = match ($provider) {
				'ozon_seller' => KeyValidator::ozonSeller($k['client_id'], $k['secret']),
				'ozon_performance' => KeyValidator::ozonPerformance($k['client_id'], $k['secret']),
				'wb' => KeyValidator::wb($k['secret']),
			};
			$conn->store($provider, $k['client_id'] !== '' ? $k['client_id'] : null, $k['secret'], $check['status'],
				($check['details'] ?? []) + ['notes' => $check['notes'], 'message' => $check['message'], 'sample' => true]);
		}

		// Продажи и расходы приходят через тот же импорт, что работал бы с API.
		$importer = new Importer($db);
		$to = self::syncTo();
		$importer->sync(new OzonAdapter(), new MockTransport('ozon', 1), self::SYNC_FROM, $to);
		$importer->sync(new WbAdapter(), new MockTransport('wb', 1), self::SYNC_FROM, $to);

		$db->insert('audit_log', ['action' => 'demo.created', 'details' => 'Демо-данные загружены из тестового контура Ozon и WB']);
		return $db;
	}

	/** Конец окна загрузки: сегодня, но не раньше конца данных тестового контура. */
	public static function syncTo(): string
	{
		return max(date('Y-m-d'), '2026-12-31');
	}

	/** Удаляем брошенные песочницы: старше двух недель и сверх лимита. */
	public static function cleanup(): void
	{
		$files = glob(self::dir() . '/*.sqlite') ?: [];
		$now = time();
		$alive = [];
		foreach ($files as $f) {
			$m = (int) @filemtime($f);
			if ($now - $m > self::TTL_DAYS * 86400) {
				@unlink($f);
			} else {
				$alive[$f] = $m;
			}
		}
		if (count($alive) > self::MAX_SANDBOXES) {
			asort($alive);
			foreach (array_slice(array_keys($alive), 0, count($alive) - self::MAX_SANDBOXES) as $f) {
				@unlink($f);
			}
		}
	}
}
