<?php
/**
 * Роутер для локального запуска встроенным сервером PHP:
 *   php -S localhost:8080 router.php
 * Встроенный сервер не читает .htaccess, поэтому закрытые папки
 * закрываем здесь — локально всё ведёт себя как на хостинге.
 */
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
if (preg_match('#^/(app|data|tests|sql|seed|mock|docs)(/|$)#', $path) || preg_match('#/\.|\.(sqlite|key|md|json|lock|log)$#', $path)) {
	http_response_code(404);
	exit('Not found');
}
header('X-Robots-Tag: noindex, nofollow, noarchive');
if ($path !== '/' && is_file(__DIR__ . $path)) {
	return false; // статику отдаёт сам сервер
}
require __DIR__ . '/index.php';
