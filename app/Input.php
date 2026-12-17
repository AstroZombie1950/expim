<?php
declare(strict_types=1);

namespace Expim;

/**
 * Разбор и проверка полей формы. Ошибки копятся по полям и уходят
 * в интерфейс одной пачкой — он подсвечивает каждое поле со своим текстом.
 */
final class Input
{
	/** @var array<string, string> */
	public array $errors = [];

	public function __construct(private readonly array $data)
	{
	}

	public function has(string $f): bool
	{
		return isset($this->data[$f]) && trim((string) $this->data[$f]) !== '';
	}

	public function raw(string $f): mixed
	{
		return $this->data[$f] ?? null;
	}

	public function str(string $f, int $max = 200, bool $required = false, string $label = 'Поле'): ?string
	{
		$v = trim((string) ($this->data[$f] ?? ''));
		$v = preg_replace('/\s+/u', ' ', $v) ?? '';
		if ($v === '') {
			if ($required) {
				$this->errors[$f] = "{$label}: заполните";
			}
			return null;
		}
		if (mb_strlen($v) > $max) {
			$this->errors[$f] = "{$label}: не длиннее {$max} символов";
		}
		return $v;
	}

	public function date(string $f, bool $required = true): ?string
	{
		$v = trim((string) ($this->data[$f] ?? ''));
		if ($v === '') {
			if ($required) {
				$this->errors[$f] = 'Укажите дату';
			}
			return null;
		}
		// принимаем и ISO, и то, что пишут руками: 05.12.2026
		if (preg_match('/^(\d{1,2})\.(\d{1,2})\.(\d{4})$/', $v, $m)) {
			$v = sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
		}
		$d = \DateTimeImmutable::createFromFormat('!Y-m-d', $v);
		if (!$d || $d->format('Y-m-d') !== $v) {
			$this->errors[$f] = 'Дата в формате ДД.ММ.ГГГГ';
			return null;
		}
		if ($v < '2000-01-01') {
			$this->errors[$f] = 'Слишком ранняя дата';
			return null;
		}
		if ($v > date('Y-m-d', strtotime('+1 year'))) {
			$this->errors[$f] = 'Дата больше чем на год вперёд — проверьте год';
			return null;
		}
		return $v;
	}

	public function int(string $f, int $min, int $max, bool $required = true, string $label = 'Количество'): ?int
	{
		$v = trim(str_replace(["\u{00A0}", "\u{202F}", ' '], '', (string) ($this->data[$f] ?? '')));
		if ($v === '') {
			if ($required) {
				$this->errors[$f] = "{$label}: заполните";
			}
			return null;
		}
		if (!preg_match('/^-?\d+$/', $v)) {
			$this->errors[$f] = "{$label}: целое число";
			return null;
		}
		$n = (int) $v;
		if ($n < $min || $n > $max) {
			$this->errors[$f] = $n < $min ? "{$label}: не меньше {$min}" : "{$label}: не больше " . number_format($max, 0, ',', ' ');
			return null;
		}
		return $n;
	}

	/** Сумма в рублях → копейки. */
	public function money(string $f, bool $required = true, bool $allowZero = true, string $label = 'Сумма'): ?int
	{
		$v = trim((string) ($this->data[$f] ?? ''));
		if ($v === '') {
			if ($required) {
				$this->errors[$f] = "{$label}: заполните";
			}
			return null;
		}
		try {
			$k = Money::fromRub($v);
		} catch (\InvalidArgumentException) {
			$this->errors[$f] = "{$label}: число, копейки через запятую";
			return null;
		}
		if ($k < 0) {
			$this->errors[$f] = "{$label}: не может быть отрицательной";
			return null;
		}
		if ($k === 0 && !$allowZero) {
			$this->errors[$f] = "{$label}: больше нуля";
			return null;
		}
		if ($k > 100_000_000_000) {
			$this->errors[$f] = "{$label}: слишком большая";
			return null;
		}
		return $k;
	}

	public function in(string $f, array $allowed, bool $required = true, string $msg = 'Выберите значение'): ?string
	{
		$v = (string) ($this->data[$f] ?? '');
		if ($v === '') {
			if ($required) {
				$this->errors[$f] = $msg;
			}
			return null;
		}
		if (!in_array($v, $allowed, true)) {
			$this->errors[$f] = $msg;
			return null;
		}
		return $v;
	}

	public function id(string $f, bool $required = true, string $msg = 'Выберите значение'): ?int
	{
		$v = $this->data[$f] ?? null;
		if ($v === null || $v === '' || $v === 0 || $v === '0') {
			if ($required) {
				$this->errors[$f] = $msg;
			}
			return null;
		}
		if (!is_int($v) && !(is_string($v) && ctype_digit($v))) {
			$this->errors[$f] = $msg;
			return null;
		}
		return (int) $v;
	}

	public function fail(string $f, string $msg): void
	{
		$this->errors[$f] ??= $msg;
	}

	public function ok(): bool
	{
		return !$this->errors;
	}

	/** Бросить ошибку валидации, если есть хоть одна. */
	public function check(): void
	{
		if ($this->errors) {
			throw new ValidationError('Проверьте выделенные поля', $this->errors);
		}
	}
}
