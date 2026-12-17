<?php
declare(strict_types=1);

namespace Expim;

/** Форматирование для текстов ошибок и журнала. Интерфейс форматирует сам, на клиенте. */
final class Format
{
	public static function date(string $iso): string
	{
		$d = \DateTimeImmutable::createFromFormat('!Y-m-d', substr($iso, 0, 10));
		return $d ? $d->format('d.m.Y') : $iso;
	}

	/** Копейки → «1 500 ₽» или «1 500,50 ₽». Пробел — неразрывный узкий, как в интерфейсе. */
	public static function money(int $kopecks): string
	{
		$sign = $kopecks < 0 ? '−' : '';
		$abs = abs($kopecks);
		$rub = intdiv($abs, 100);
		$kop = $abs % 100;
		$s = number_format($rub, 0, ',', "\u{202F}");
		if ($kop !== 0) {
			$s .= ',' . str_pad((string) $kop, 2, '0', STR_PAD_LEFT);
		}
		return $sign . $s . "\u{00A0}₽";
	}

	public static function mp(string $code): string
	{
		return match ($code) {
			'ozon'  => 'Ozon',
			'wb'    => 'WB',
			default => 'без площадки',
		};
	}
}
