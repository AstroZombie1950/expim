<?php
declare(strict_types=1);

/**
 * Оболочка приложения. Без входа — страница входа, после входа — интерфейс
 * (данные он берёт из api.php). Тема и начальные данные пользователя
 * вписываются сразу в HTML, чтобы интерфейс не моргал при загрузке.
 */

use Expim\Auth;
use Expim\Workspace;

require __DIR__ . '/app/bootstrap.php';

header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');
header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self' 'unsafe-inline'; script-src 'self'; connect-src 'self'; object-src 'none'; base-uri 'self'; frame-ancestors 'self'");

$base = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/') . '/';
$auth = new Auth($base);
$auth->start();
try {
	$in = $auth->resume();
} catch (Throwable $e) {
	error_log('[expim index] ' . $e->getMessage());
	$in = false;
}
$csrf = $auth->csrf();
session_write_close();

$v = static fn(string $f): string => $base . $f . '?v=' . substr((string) filemtime(__DIR__ . '/' . $f), -6);
$e = static fn(?string $s): string => htmlspecialchars((string) $s, ENT_QUOTES);

$scheme = Auth::https() ? 'https' : 'http';
$host = $_SERVER['HTTP_HOST'] ?? 'localhost';
$url = "{$scheme}://{$host}{$base}";

$title = 'EXPIM — управленческая аналитика Ozon и Wildberries';
$desc = 'Прототип модуля учёта: себестоимость по FIFO, остатки, прибыль и маржинальность по товарам и площадкам, импорт из API маркетплейсов и ИИ-ассистент с доступом к базе.';

$theme = $in ? (string) $auth->user['theme'] : 'light';
$boot = $in ? ['user' => $auth->publicUser(), 'base' => $base] : ['base' => $base];
?>
<!DOCTYPE html>
<html lang="ru" data-theme="<?= $e($theme) ?>">
<head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
	<meta name="robots" content="noindex, nofollow, noarchive">
	<meta name="csrf" content="<?= $e($csrf) ?>">
	<meta name="color-scheme" content="light dark">
	<title><?= $e($title) ?></title>
	<meta name="description" content="<?= $e($desc) ?>">

	<meta property="og:type" content="website">
	<meta property="og:locale" content="ru_RU">
	<meta property="og:site_name" content="EXPIM · прототип">
	<meta property="og:title" content="<?= $e($title) ?>">
	<meta property="og:description" content="<?= $e($desc) ?>">
	<meta property="og:url" content="<?= $e($url) ?>">
	<meta property="og:image" content="<?= $e($url) ?>assets/og.png">
	<meta property="og:image:width" content="1200">
	<meta property="og:image:height" content="630">
	<meta property="og:image:alt" content="EXPIM — сводка управленческой аналитики">
	<meta name="twitter:card" content="summary_large_image">

	<link rel="icon" href="<?= $e($base) ?>assets/favicon.svg" type="image/svg+xml">
	<link rel="stylesheet" href="<?= $e($v('assets/app.css')) ?>">
<?php foreach (['core', 'ui', 'charts', 'help', 'views-dashboard', 'views-operations', 'views-stock', 'views-assistant', 'views-settings', 'app'] as $js): ?>
	<script src="<?= $e($v("assets/js/{$js}.js")) ?>" defer></script>
<?php endforeach; ?>
</head>
<body class="<?= $in ? 'is-app' : 'is-login' ?>">
	<script type="application/json" id="boot"><?= json_encode($boot, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
<?php if (!$in): ?>
	<main class="login">
		<section class="login__card" aria-labelledby="login-title">
			<div class="brand brand--lg">
				<span class="brand__mark" aria-hidden="true"></span>
				<span class="brand__name">EXPIM</span>
			</div>
			<h1 id="login-title" class="login__title">Управленческая аналитика</h1>
			<p class="login__lead">Прибыль, себестоимость по FIFO и остатки по товарам на Ozon и Wildberries</p>

			<form class="form" id="login-form" novalidate>
				<div class="field">
					<label class="field__label" for="login">Логин</label>
					<input class="input" id="login" name="login" autocomplete="username" autocapitalize="none" spellcheck="false">
					<div class="field__error" aria-live="polite"></div>
				</div>
				<div class="field">
					<label class="field__label" for="password">Пароль</label>
					<div class="input-wrap">
						<input class="input" id="password" name="password" type="password" autocomplete="current-password">
						<button class="input-wrap__btn" type="button" data-toggle-password aria-label="Показать пароль"></button>
					</div>
					<div class="field__error" aria-live="polite"></div>
				</div>
				<button class="btn btn--primary btn--block btn--lg" type="submit">Войти</button>
			</form>

			<div class="login__demo">
				<div>
					<div class="login__demo-title">Демо-доступ</div>
					<div class="login__demo-creds"><span>Логин</span><b><?= $e(Workspace::DEMO_LOGIN) ?></b><span>Пароль</span><b><?= $e(Workspace::DEMO_PASSWORD) ?></b></div>
				</div>
				<button class="btn btn--ghost btn--sm" type="button" data-fill-demo>Подставить</button>
			</div>
			<p class="login__note">У каждого гостя своя копия базы: можно добавлять операции, менять пароль и ключи — другим это не помешает. Забыли новый пароль? <button class="link" type="button" data-reset-demo>Начать с исходных данных</button></p>
		</section>
		<p class="login__foot">Прототип · тестовое задание · данные вымышленные</p>
	</main>
<?php else: ?>
	<div class="app" id="app">
		<aside class="sidebar" id="sidebar" aria-label="Разделы">
			<div class="sidebar__head">
				<a class="brand" href="#/dashboard" aria-label="EXPIM — на сводку">
					<span class="brand__mark" aria-hidden="true"></span>
					<span class="brand__name">EXPIM</span>
				</a>
			</div>
			<nav class="nav" id="nav"></nav>
			<div class="sidebar__foot" id="sidebar-user"></div>
		</aside>
		<div class="sidebar-backdrop" data-close-sidebar></div>

		<div class="main">
			<header class="topbar" id="topbar">
				<button class="icon-btn topbar__menu" type="button" data-open-sidebar aria-label="Меню"></button>
				<div class="topbar__title" id="page-title"></div>
				<div class="topbar__tools" id="topbar-tools"></div>
				<button class="icon-btn" type="button" data-help aria-label="Справка" title="Справка"></button>
			</header>
			<main class="page" id="page" tabindex="-1"></main>
		</div>
	</div>
	<div id="layers"></div>
	<noscript><p class="noscript">Для работы интерфейса нужен JavaScript.</p></noscript>
<?php endif; ?>
	<div class="toasts" id="toasts" aria-live="polite"></div>
</body>
</html>
