<?php
declare(strict_types=1);

namespace Expim;

/** Ошибка, которую видит пользователь: текст + ошибки по полям формы. HTTP 422. */
final class ValidationError extends \RuntimeException
{
	public function __construct(string $message, public readonly array $fields = [], public readonly int $status = 422)
	{
		parent::__construct($message);
	}
}
