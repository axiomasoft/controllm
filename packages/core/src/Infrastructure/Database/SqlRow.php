<?php

declare(strict_types=1);

namespace ControLlm\Infrastructure\Database;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use Packman\Attributes\Internal;

/**
 * Typed SQL row reader for explicit ledger queries without Eloquent lazy-loading under locks.
 *
 * @internal
 */
#[Internal]
final readonly class SqlRow
{
    /** @param array<string, mixed> $values */
    private function __construct(private array $values) {}

    /** @param array<int, mixed> $bindings */
    public static function one(string $sql, array $bindings = [], ?ConnectionInterface $connection = null): ?self
    {
        $db = $connection ?? DB::connection();
        $row = $db->selectOne($sql, $bindings);

        return $row === null ? null : self::from($row);
    }

    /**
     * @param  array<int, mixed>  $bindings
     * @return list<self>
     */
    public static function all(string $sql, array $bindings = [], ?ConnectionInterface $connection = null): array
    {
        $db = $connection ?? DB::connection();

        return array_values(array_map(self::from(...), $db->select($sql, $bindings)));
    }

    /** Placeholders for an IN-list: values stay in bindings, never interpolated. */
    public static function placeholders(int $count): string
    {
        if ($count < 1) {
            throw new InvalidArgumentException('IN list requires at least one value.');
        }

        return implode(', ', array_fill(0, $count, '?'));
    }

    public function string(string $column): string
    {
        $value = $this->values[$column] ?? null;

        return is_string($value) ? $value : throw new LogicException('Expected text column: '.$column);
    }

    public function nullableString(string $column): ?string
    {
        return ($this->values[$column] ?? null) === null ? null : $this->string($column);
    }

    public function int(string $column): int
    {
        $value = $this->values[$column] ?? null;
        if (is_string($value) && preg_match('/^-?\d+$/D', $value) === 1) {
            $value = (int) $value;
        }

        return is_int($value) ? $value : throw new LogicException('Expected integer column: '.$column);
    }

    public function nullableInt(string $column): ?int
    {
        return ($this->values[$column] ?? null) === null ? null : $this->int($column);
    }

    public function bool(string $column): bool
    {
        $value = $this->values[$column] ?? null;

        return is_bool($value) ? $value : throw new LogicException('Expected boolean column: '.$column);
    }

    /** @return numeric-string */
    public function decimal(string $column, int $scale = 8): string
    {
        $value = $this->string($column);
        if (preg_match('/^[0-9]+(?:\.[0-9]{1,8})?$/D', $value) !== 1 || ! is_numeric($value)) {
            throw new LogicException('Expected exact monetary column: '.$column);
        }

        return bcadd($value, '0', $scale);
    }

    public static function from(mixed $row): self
    {
        if (! is_object($row)) {
            throw new LogicException('Database row must be an object.');
        }
        /** @var array<string, mixed> $values */
        $values = get_object_vars($row);

        return new self($values);
    }
}
