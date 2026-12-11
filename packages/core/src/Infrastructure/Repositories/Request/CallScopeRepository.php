<?php

declare(strict_types=1);

namespace ControLlm\Infrastructure\Repositories\Request;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use ControLlm\Configuration\ControLlmOptions;
use ControLlm\Database\SchemaTables;
use ControLlm\Infrastructure\Database\TransactionGuard;
use DateTimeImmutable;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Packman\Attributes\Api;

/**
 * Owns `{$p}call_scopes` (immutable spend-scope linkage and TTL-bounded ephemeral provider state).
 */
#[Api(since: '1.0')]
final readonly class CallScopeRepository
{
    public const int DEFAULT_TTL_DAYS = 30;

    public function __construct(
        private ControLlmOptions $options = new ControLlmOptions,
    ) {}

    public function recordScopeLocked(string $physicalCallId, string $spendScopeKey): void
    {
        if (trim($spendScopeKey) === '') {
            throw new InvalidArgumentException('Spend scope key must be non-empty.');
        }

        $db = $this->db();
        TransactionGuard::requireActive('CallScopeRepository::recordScopeLocked', $db);
        $table = SchemaTables::table('call_scopes', $db);

        $db->insert(
            "INSERT INTO {$table} (physical_call_id, spend_scope_key, expires_at, created_at, updated_at)
             VALUES (?, ?, NULL, clock_timestamp(), clock_timestamp())
             ON CONFLICT (physical_call_id) DO UPDATE SET
                 spend_scope_key = COALESCE({$table}.spend_scope_key, EXCLUDED.spend_scope_key),
                 updated_at = clock_timestamp()",
            [$physicalCallId, $spendScopeKey],
        );
    }

    public function getProviderState(string $physicalCallId): ?string
    {
        $db = $this->db();
        $table = SchemaTables::table('call_scopes', $db);
        $payload = $db->table($table)
            ->where('physical_call_id', $physicalCallId)
            ->value('provider_state');

        return is_string($payload) && $payload !== '' ? $payload : null;
    }

    public function putProviderState(
        string $physicalCallId,
        string $payloadJson,
        ?CarbonInterface $at = null,
        ?int $ttlDays = self::DEFAULT_TTL_DAYS,
    ): void {
        $now = $at !== null ? CarbonImmutable::instance($at)->utc() : CarbonImmutable::now('UTC');
        $expiresAt = $ttlDays !== null ? $now->addDays($ttlDays) : null;
        $db = $this->db();
        $table = SchemaTables::table('call_scopes', $db);

        $db->statement(
            "INSERT INTO {$table} (physical_call_id, provider_state, expires_at, created_at, updated_at)
             VALUES (?, ?::jsonb, ?::timestamptz, ?::timestamptz, ?::timestamptz)
             ON CONFLICT (physical_call_id) DO UPDATE SET
                 provider_state = EXCLUDED.provider_state,
                 expires_at = EXCLUDED.expires_at,
                 updated_at = EXCLUDED.updated_at",
            [
                $physicalCallId,
                $payloadJson,
                $expiresAt?->format('Y-m-d H:i:s.uP'),
                $now->format('Y-m-d H:i:s.uP'),
                $now->format('Y-m-d H:i:s.uP'),
            ],
        );
    }

    /**
     * Prunes expired ephemeral `provider_state` in bounded locked batches:
     * (a) deletes scope-less rows, (b) clears only `provider_state` and `expires_at` on scoped rows.
     */
    public function pruneExpired(DateTimeImmutable $now, int $batchSize = 1000): int
    {
        if ($batchSize < 1) {
            throw new InvalidArgumentException('Batch size must be >= 1.');
        }

        $db = $this->db();
        $table = SchemaTables::table('call_scopes', $db);
        $cutoff = CarbonImmutable::instance($now)->utc()->format('Y-m-d H:i:s.uP');
        $affected = 0;

        do {
            $deleted = $db->delete(
                "DELETE FROM {$table} WHERE physical_call_id IN (
                    SELECT physical_call_id FROM {$table}
                    WHERE expires_at <= ?::timestamptz AND spend_scope_key IS NULL
                    ORDER BY expires_at LIMIT ? FOR UPDATE SKIP LOCKED
                )",
                [$cutoff, $batchSize],
            );
            $affected += $deleted;
        } while ($deleted === $batchSize);

        do {
            $cleared = $db->update(
                "UPDATE {$table} SET provider_state = NULL, expires_at = NULL, updated_at = ?::timestamptz
                 WHERE physical_call_id IN (
                    SELECT physical_call_id FROM {$table}
                    WHERE expires_at <= ?::timestamptz AND spend_scope_key IS NOT NULL
                    ORDER BY expires_at LIMIT ? FOR UPDATE SKIP LOCKED
                 )",
                [$cutoff, $cutoff, $batchSize],
            );
            $affected += $cleared;
        } while ($cleared === $batchSize);

        return $affected;
    }

    private function db(): Connection
    {
        return DB::connection($this->options->connection);
    }
}
