<?php
declare(strict_types=1);

/**
 * Общая точка входа: автозагрузка, пути, обработка ошибок.
 *
 * Любое предупреждение PHP превращается в исключение. Это не педантизм:
 * на хостинге PHP 8.5, и Deprecated, выведенный в тело ответа, ломает
 * JSON для интерфейса. Пусть лучше упадёт громко на локальной проверке,
 * чем тихо испортит ответ в бою.
 */

const EXPIM_ROOT = __DIR__ . '/..';
const EXPIM_DATA = EXPIM_ROOT . '/data';

spl_autoload_register(static function (string $class): void {
	if (!str_starts_with($class, 'Expim\\')) {
		return;
	}
	$path = __DIR__ . '/' . str_replace('\\', '/', substr($class, 6)) . '.php';
	if (is_file($path)) {
		require $path;
	}
});

ini_set('display_errors', '0');
ini_set('log_errors', '1');
if (is_dir(EXPIM_DATA) && is_writable(EXPIM_DATA)) {
	ini_set('error_log', EXPIM_DATA . '/php-errors.log');
}
error_reporting(E_ALL);
date_default_timezone_set('Europe/Moscow');
mb_internal_encoding('UTF-8');

set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
	if (!(error_reporting() & $severity)) {
		return false;
	}
	throw new ErrorException($message, 0, $severity, $file, $line);
});
