<?php
declare(strict_types=1);

namespace Expim;

use InvalidArgumentException;

/** Деньги в системе — целые копейки. Здесь — перевод из того, что присылают люди и площадки. */
final class Money
{
	/**
	 * Рубли → копейки. Понимает число из JSON (1500, 1500.5) и строку
	 * в любом из встречающихся форматов: «1 500,50», «1500.50», «150,00 ₽».
	 */
	public static function fromRub(int|float|string $v): int
	{
		if (is_int($v)) {
			return $v * 100;
		}
		if (is_float($v)) {
			return (int) round($v * 100);
		}
		$s = str_replace(["\u{00A0}", "\u{202F}", ' ', '₽', 'руб.', 'руб'], '', trim($v));
		$s = str_replace(',', '.', $s);
		if (!preg_match('/^-?\d+(\.\d{1,2})?$/', $s)) {
			throw new InvalidArgumentException("Не похоже на сумму: «{$v}»");
		}
		$neg = str_starts_with($s, '-');
		$s = ltrim($s, '-');
		[$rub, $kop] = array_pad(explode('.', $s, 2), 2, '0');
		$kop = str_pad($kop, 2, '0');
		$total = (int) $rub * 100 + (int) $kop;
		return $neg ? -$total : $total;
	}
}
