<?php
declare(strict_types=1);

namespace Expim;

use PDO;
use PDOStatement;
use Throwable;

/** Тонкая обёртка над PDO: подготовленные запросы и транзакции, ничего лишнего. */
final class Db
{
	public readonly PDO $pdo;
	private int $depth = 0;

	public function __construct(string $path)
	{
		$this->pdo = new PDO('sqlite:' . $path, null, null, [
			PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
			PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
			PDO::ATTR_STRINGIFY_FETCHES  => false,
			PDO::ATTR_TIMEOUT            => 5,
		]);
		$this->pdo->exec('PRAGMA foreign_keys = ON');
		$this->pdo->exec('PRAGMA busy_timeout = 5000');
	}

	public function run(string $sql, array $params = []): PDOStatement
	{
		$st = $this->pdo->prepare($sql);
		foreach ($params as $k => $v) {
			$name = is_int($k) ? $k + 1 : (str_starts_with($k, ':') ? $k : ':' . $k);
			$type = match (true) {
				is_int($v)  => PDO::PARAM_INT,
				is_bool($v) => PDO::PARAM_BOOL,
				$v === null => PDO::PARAM_NULL,
				default     => PDO::PARAM_STR,
			};
			$st->bindValue($name, $v, $type);
		}
		$st->execute();
		return $st;
	}

	/** @return list<array<string, mixed>> */
	public function all(string $sql, array $params = []): array
	{
		return $this->run($sql, $params)->fetchAll();
	}

	/** @return array<string, mixed>|null */
	public function one(string $sql, array $params = []): ?array
	{
		$row = $this->run($sql, $params)->fetch();
		return $row === false ? null : $row;
	}

	public function value(string $sql, array $params = []): mixed
	{
		$v = $this->run($sql, $params)->fetchColumn();
		return $v === false ? null : $v;
	}

	public function insert(string $table, array $data): int
	{
		$cols = array_keys($data);
		$sql = sprintf(
			'INSERT INTO %s (%s) VALUES (%s)',
			$table,
			implode(', ', $cols),
			implode(', ', array_map(static fn(string $c): string => ':' . $c, $cols)),
		);
		$this->run($sql, $data);
		return (int) $this->pdo->lastInsertId();
	}

	public function update(string $table, array $data, int $id): void
	{
		$set = implode(', ', array_map(static fn(string $c): string => "$c = :$c", array_keys($data)));
		$data['__id'] = $id;
		$this->run("UPDATE $table SET $set WHERE id = :__id", $data);
	}

	/**
	 * Транзакция с поддержкой вложенности: внутренний вызов просто
	 * выполняется внутри внешней, откат — всей операции целиком.
	 *
	 * @template T
	 * @param callable(): T $fn
	 * @return T
	 */
	public function tx(callable $fn): mixed
	{
		if ($this->depth > 0) {
			$this->depth++;
			try {
				return $fn();
			} finally {
				$this->depth--;
			}
		}
		$this->pdo->exec('BEGIN IMMEDIATE');
		$this->depth = 1;
		try {
			$result = $fn();
			$this->pdo->exec('COMMIT');
			return $result;
		} catch (Throwable $e) {
			$this->pdo->exec('ROLLBACK');
			throw $e;
		} finally {
			$this->depth = 0;
		}
	}
}
