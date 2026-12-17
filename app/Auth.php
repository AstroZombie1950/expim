<?php
declare(strict_types=1);

namespace Expim;

/**
 * Вход, сессия, пароль.
 *
 * Сессия хранит: песочницу, пользователя и версию его сессий. Смена пароля
 * увеличивает версию — все прочие входы с прежним паролем становятся
 * недействительными, текущий продолжает работать.
 */
final class Auth
{
	private const MAX_ATTEMPTS = 5;
	private const LOCK_MINUTES = 10;

	public ?Db $db = null;
	public ?array $user = null;
	public ?string $ws = null;

	public function __construct(private readonly string $basePath)
	{
	}

	public function start(): void
	{
		if (session_status() === PHP_SESSION_ACTIVE) {
			return;
		}
		session_name('EXPIMSID');
		session_set_cookie_params([
			'lifetime' => 0,
			'path' => $this->basePath,
			'secure' => self::https(),
			'httponly' => true,
			'samesite' => 'Lax',
		]);
		session_start();
		if (empty($_SESSION['csrf'])) {
			$_SESSION['csrf'] = bin2hex(random_bytes(16));
		}
	}

	public static function https(): bool
	{
		return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
			|| ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
	}

	public function csrf(): string
	{
		return (string) ($_SESSION['csrf'] ?? '');
	}

	/** Восстановить вход из сессии. true — пользователь внутри. */
	public function resume(): bool
	{
		$ws = (string) ($_SESSION['ws'] ?? '');
		$uid = (int) ($_SESSION['uid'] ?? 0);
		if ($uid === 0 || !Workspace::exists($ws)) {
			return false;
		}
		$db = Workspace::open($ws);
		if (Workspace::isOutdated($db)) {
			return false;
		}
		$user = $db->one('SELECT * FROM users WHERE id = ?', [$uid]);
		if (!$user || (int) $user['session_version'] !== (int) ($_SESSION['sv'] ?? 0)) {
			return false;
		}
		$this->db = $db;
		$this->user = $user;
		$this->ws = $ws;
		return true;
	}

	/** Песочница этого браузера: из cookie, а если её нет или она устарела — новая. */
	public function sandbox(): string
	{
		$ws = (string) ($_COOKIE[Workspace::COOKIE] ?? '');
		if (Workspace::exists($ws) && !Workspace::isOutdated(Workspace::open($ws))) {
			return $ws;
		}
		return $this->newSandbox();
	}

	public function newSandbox(): string
	{
		$ws = Workspace::create();
		setcookie(Workspace::COOKIE, $ws, [
			'expires' => time() + 14 * 86400,
			'path' => $this->basePath,
			'secure' => self::https(),
			'httponly' => true,
			'samesite' => 'Lax',
		]);
		$_COOKIE[Workspace::COOKIE] = $ws;
		return $ws;
	}

	public function login(string $login, string $password): void
	{
		$login = mb_strtolower(trim($login));
		$errors = [];
		if ($login === '') {
			$errors['login'] = 'Введите логин';
		}
		if ($password === '') {
			$errors['password'] = 'Введите пароль';
		}
		if ($errors) {
			throw new ValidationError('Заполните поля', $errors);
		}

		$ws = $this->sandbox();
		$db = Workspace::open($ws);
		touch(Workspace::path($ws));

		$recent = (int) $db->value(
			"SELECT COUNT(*) FROM login_attempts WHERE login = ? AND at > datetime('now', ?)",
			[$login, '-' . self::LOCK_MINUTES . ' minutes'],
		);
		if ($recent >= self::MAX_ATTEMPTS) {
			throw new ValidationError('Слишком много неудачных попыток. Подождите ' . self::LOCK_MINUTES . ' минут или сбросьте демо', [], 429);
		}

		$user = $db->one('SELECT * FROM users WHERE login = ?', [$login]);
		if (!$user || !password_verify($password, (string) $user['password_hash'])) {
			$db->insert('login_attempts', ['login' => $login, 'ip' => $_SERVER['REMOTE_ADDR'] ?? null]);
			$left = self::MAX_ATTEMPTS - $recent - 1;
			throw new ValidationError('Неверный логин или пароль', [
				'password' => $left > 0 ? "Неверный логин или пароль. Осталось попыток: {$left}" : 'Неверный логин или пароль',
			], 401);
		}

		if (password_needs_rehash((string) $user['password_hash'], PASSWORD_DEFAULT)) {
			$db->run('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), $user['id']]);
		}
		$db->run('DELETE FROM login_attempts WHERE login = ?', [$login]);
		$db->run("UPDATE users SET last_login_at = datetime('now') WHERE id = ?", [$user['id']]);
		$db->insert('audit_log', ['user_id' => $user['id'], 'action' => 'auth.login']);

		session_regenerate_id(true);
		$_SESSION['ws'] = $ws;
		$_SESSION['uid'] = (int) $user['id'];
		$_SESSION['sv'] = (int) $user['session_version'];
	}

	public function logout(): void
	{
		$csrf = $_SESSION['csrf'] ?? null;
		$_SESSION = ['csrf' => $csrf];
		session_regenerate_id(true);
	}

	public function changePassword(string $current, string $new, string $confirm): void
	{
		$errors = [];
		if (!password_verify($current, (string) $this->user['password_hash'])) {
			$errors['current'] = 'Текущий пароль указан неверно';
		}
		if (mb_strlen($new) < 8) {
			$errors['new'] = 'Не короче 8 символов';
		} elseif (!preg_match('/\pL/u', $new) || !preg_match('/\d/', $new)) {
			$errors['new'] = 'Нужны и буквы, и цифры';
		} elseif ($new === $current) {
			$errors['new'] = 'Новый пароль совпадает с текущим';
		} elseif (mb_strtolower($new) === mb_strtolower((string) $this->user['login'])) {
			$errors['new'] = 'Пароль не должен совпадать с логином';
		}
		if (!isset($errors['new']) && $confirm !== $new) {
			$errors['confirm'] = 'Пароли не совпадают';
		}
		if ($errors) {
			throw new ValidationError('Пароль не изменён', $errors);
		}
		$sv = (int) $this->user['session_version'] + 1;
		$this->db->run(
			"UPDATE users SET password_hash = ?, session_version = ?, password_changed_at = datetime('now') WHERE id = ?",
			[password_hash($new, PASSWORD_DEFAULT), $sv, $this->user['id']],
		);
		$this->db->insert('audit_log', ['user_id' => $this->user['id'], 'action' => 'auth.password']);
		$_SESSION['sv'] = $sv;
	}

	/** Данные пользователя для интерфейса — без хэша пароля. */
	public function publicUser(): array
	{
		$u = $this->user;
		return [
			'id' => (int) $u['id'], 'login' => $u['login'], 'name' => $u['name'], 'email' => $u['email'],
			'position' => $u['position'], 'avatar_color' => $u['avatar_color'], 'theme' => $u['theme'],
			'default_period' => $u['default_period'], 'password_changed_at' => $u['password_changed_at'],
			'last_login_at' => $u['last_login_at'],
		];
	}
}
