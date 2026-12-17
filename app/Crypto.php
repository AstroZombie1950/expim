<?php
declare(strict_types=1);

namespace Expim;

use RuntimeException;

/**
 * Шифрование секретов (API-ключей) в базе. Ключ шифрования лежит отдельно
 * от базы, в data/app.key: утёкшая база без него ключей не раскрывает.
 * В рабочей системе ключ шифрования — в переменной окружения или в
 * хранилище секретов, а не в файле рядом с данными.
 */
final class Crypto
{
	private static function key(): string
	{
		$path = EXPIM_DATA . '/app.key';
		if (!is_file($path)) {
			$tmp = $path . '.' . bin2hex(random_bytes(4));
			file_put_contents($tmp, base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)));
			chmod($tmp, 0600);
			if (!is_file($path)) {
				rename($tmp, $path);
			} else {
				unlink($tmp);
			}
		}
		$key = base64_decode((string) file_get_contents($path), true);
		if ($key === false || strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
			throw new RuntimeException('Повреждён ключ шифрования data/app.key');
		}
		return $key;
	}

	public static function encrypt(string $plain): string
	{
		$nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
		return base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, self::key()));
	}

	public static function decrypt(string $enc): string
	{
		$raw = base64_decode($enc, true);
		if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
			throw new RuntimeException('Секрет повреждён');
		}
		$nonce = substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
		$plain = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $nonce, self::key());
		if ($plain === false) {
			throw new RuntimeException('Секрет не расшифровывается: сменился ключ шифрования');
		}
		return $plain;
	}

	/** «sk-proj-…a1b2» — видно, какой ключ, но не сам ключ. */
	public static function mask(string $secret): string
	{
		$len = mb_strlen($secret);
		if ($len <= 8) {
			return str_repeat('•', $len);
		}
		$head = preg_match('/^(sk-proj-|sk-)/', $secret, $m) ? $m[1] : mb_substr($secret, 0, 4);
		return $head . '••••' . mb_substr($secret, -4);
	}
}
