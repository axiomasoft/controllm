<?php

declare(strict_types=1);

namespace ControLlm\Infrastructure\Repositories\Request;

use ControLlm\Domain\Dto\Requests\FinancialAmount;
use ControLlm\Infrastructure\Database\SqlRow;
use Illuminate\Database\ConnectionInterface;
use Packman\Attributes\Api;

/**
 * Typed SQL row wrapper for explicit ledger queries without Eloquent lazy-loading under locks.
 */
#[Api(since: '1.0')]
final readonly class ProviderRow
{
    private function __construct(private SqlRow $row) {}

    /** @param array<int, mixed> $bindings */
    public static function one(string $sql, array $bindings = [], ?ConnectionInterface $connection = null): ?self
    {
        $row = SqlRow::one($sql, $bindings, $connection);

        return $row === null ? null : new self($row);
    }

    /**
     * @param  array<int, mixed>  $bindings
     * @return list<self>
     */
    public static function all(string $sql, array $bindings = [], ?ConnectionInterface $connection = null): array
    {
        return array_map(static fn (SqlRow $row): self => new self($row), SqlRow::all($sql, $bindings, $connection));
    }

    /** Placeholders for an IN-list: values are passed in bindings, never interpolated. */
    public static function placeholders(int $count): string
    {
        return SqlRow::placeholders($count);
    }

    public function string(string $column): string
    {
        return $this->row->string($column);
    }

    public function nullableString(string $column): ?string
    {
        return $this->row->nullableString($column);
    }

    /** @return numeric-string */
    public function decimal(string $column): string
    {
        return FinancialAmount::normalize($this->row->decimal($column));
    }

    public function int(string $column): int
    {
        return $this->row->int($column);
    }

    public function nullableInt(string $column): ?int
    {
        return $this->row->nullableInt($column);
    }

    public function bool(string $column): bool
    {
        return $this->row->bool($column);
    }
}
