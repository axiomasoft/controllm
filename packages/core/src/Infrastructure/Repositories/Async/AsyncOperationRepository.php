<?php

declare(strict_types=1);

namespace ControLlm\Infrastructure\Repositories\Async;

use ControLlm\Configuration\ControLlmOptions;
use ControLlm\Contracts\Async\AsyncOperationWake;
use ControLlm\Contracts\Settings\RoutingSettingsProvider;
use ControLlm\Database\SchemaTables;
use ControLlm\Domain\Dto\Async\AsyncOperationAck;
use ControLlm\Domain\Enums\AsyncOperationStatus;
use ControLlm\Errors\WebhookBufferUnavailableException;
use ControLlm\Infrastructure\Config\ConfigRoutingSettingsProvider;
use ControLlm\Infrastructure\Repositories\Request\ProviderRow;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use LogicException;
use Packman\Attributes\Api;
use Throwable;

/**
 * Persistence and webhook deduplication repository for `{$p}async_operations`.
 */
#[Api(since: '1.0')]
final readonly class AsyncOperationRepository
{
    private const int PENDING_WEBHOOK_TTL_SECONDS = 600;

    public function __construct(
        private ControLlmOptions $options = new ControLlmOptions,
        private ?RoutingSettingsProvider $routingSettings = null,
        private ?CacheFactory $cacheFactory = null,
        private ?AsyncOperationWake $wake = null,
    ) {}

    public function create(string $physical, string $connection, string $hash, ?string $file, int $maxWait): void
    {
        $db = $this->db();
        $table = SchemaTables::table('async_operations', $db);

        $db->insert(
            "INSERT INTO {$table}(physical_call_id,connection_id,idempotency_key,request_sha256,remote_file_id,deadline_at)
             VALUES (?,?,?,decode(?,'hex'),?,clock_timestamp()+make_interval(secs => ?)) ON CONFLICT (physical_call_id) DO NOTHING",
            [$physical, $connection, $physical, $hash, $file, $maxWait],
        );

        $row = $this->get($physical);
        if ($row === null || $row->string('connection_id') !== $connection || $row->string('request_hash') !== $hash
            || $row->nullableString('remote_file_id') !== $file) {
            throw new LogicException('Immutable async operation binding drift.');
        }
    }

    public function get(string $physical): ?ProviderRow
    {
        $db = $this->db();
        $table = SchemaTables::table('async_operations', $db);
        $hours = $this->resolveRecoveryMaxHours();

        return ProviderRow::one(
            "SELECT *, encode(request_sha256,'hex') AS request_hash, deadline_at <= clock_timestamp() AS expired,
             deadline_at + interval '5 minutes' <= clock_timestamp() AS evidence_expired,
             created_at + make_interval(hours => ?) <= clock_timestamp() AS recovery_expired,
             next_poll_at > clock_timestamp() AS waiting FROM {$table} WHERE physical_call_id=?",
            [$hours, $physical],
            $db,
        );
    }

    public function canRecoverInWork(ProviderRow $operation): bool
    {
        if (AsyncOperationStatus::from($operation->string('remote_status'))->isTerminal()) {
            return ! $operation->bool('evidence_expired') || $operation->nullableString('terminal_receipt_body') !== null;
        }

        return ! $operation->bool('expired');
    }

    public function scheduleFinancialPoll(string $physical, int $delay): bool
    {
        $db = $this->db();
        $table = SchemaTables::table('async_operations', $db);

        return $db->update(
            "UPDATE {$table} SET next_poll_at=clock_timestamp()+make_interval(secs => ?),
             poll_attempts=poll_attempts+1,updated_at=clock_timestamp()
             WHERE physical_call_id=? AND next_poll_at <= clock_timestamp()",
            [$delay, $physical],
        ) === 1;
    }

    public function recordRegistrationPending(string $physical): void
    {
        $db = $this->db();
        $table = SchemaTables::table('async_operations', $db);

        $db->update(
            "UPDATE {$table} SET last_http_status=404,last_error_code='registration_pending',updated_at=clock_timestamp()
             WHERE physical_call_id=? AND remote_job_id IS NULL",
            [$physical],
        );
    }

    public function markRecoveryTtlExpired(string $physical): void
    {
        $db = $this->db();
        $table = SchemaTables::table('async_operations', $db);

        $db->update(
            "UPDATE {$table} SET last_error_code='recovery_ttl_expired',
             next_poll_at=clock_timestamp()+interval '1 day',updated_at=clock_timestamp()
             WHERE physical_call_id=?",
            [$physical],
        );
    }

    public function rememberTerminalReceipt(string $physical, string $bytes): void
    {
        $db = $this->db();
        $table = SchemaTables::table('async_operations', $db);

        $db->update(
            "UPDATE {$table} SET terminal_receipt_body=?,updated_at=clock_timestamp()
             WHERE physical_call_id=? AND terminal_receipt_body IS NULL",
            [$bytes, $physical],
        );
    }

    public function observe(
        string $physical,
        ?AsyncOperationAck $ack,
        ?int $httpStatus,
        int $delay,
        ?string $error = null,
        bool $allowTerminalBackoff = false,
    ): void {
        $db = $this->db();
        $table = SchemaTables::table('async_operations', $db);
        $terminalValues = '{'.implode(',', AsyncOperationStatus::terminalValues()).'}';
        $terminalBackoff = $allowTerminalBackoff || in_array($error, ['terminal_receipt_unavailable', 'result_unavailable'], true);

        if ($ack !== null) {
            $status = $ack->status->value;
            $db->update(
                "UPDATE {$table}
                 SET remote_job_id = coalesce(remote_job_id, ?::text),
                     remote_status = CASE WHEN remote_status::text = ANY(?::text[]) THEN remote_status ELSE coalesce(?, remote_status) END,
                     poll_attempts = poll_attempts + 1,
                     next_poll_at = CASE WHEN (remote_status::text = ANY(?::text[])) AND NOT ?::boolean THEN next_poll_at ELSE clock_timestamp() + make_interval(secs => ?) END,
                     last_http_status = ?,
                     last_error_code = ?,
                     updated_at = clock_timestamp()
                 WHERE physical_call_id = ?
                   AND (?::text IS NULL OR remote_job_id IS NULL OR remote_job_id = ?::text)
                   AND (NOT (remote_status::text = ANY(?::text[])) OR remote_status = ? OR ?::boolean)",
                [
                    $ack->jobId,
                    $terminalValues,
                    $status,
                    $terminalValues,
                    $terminalBackoff,
                    $delay,
                    $httpStatus,
                    $error,
                    $physical,
                    $ack->jobId,
                    $ack->jobId,
                    $terminalValues,
                    $status,
                    $terminalBackoff,
                ],
            );

            $this->consumePendingWebhook($physical, $ack->jobId);

            return;
        }

        if ($terminalBackoff) {
            $db->update(
                "UPDATE {$table} SET poll_attempts=poll_attempts+1,next_poll_at=clock_timestamp()+make_interval(secs => ?),
                 last_http_status=?,last_error_code=?,updated_at=clock_timestamp()
                 WHERE physical_call_id=?",
                [
                    $delay,
                    $httpStatus,
                    $error,
                    $physical,
                ],
            );

            return;
        }

        // Non-terminal error (ack === null): never overwrite next_poll_at or error metadata on an already-terminal row
        // (e.g., when a terminal webhook raced with an in-flight submit()/poll() failure).
        $db->update(
            "UPDATE {$table} SET poll_attempts=poll_attempts+1,next_poll_at=clock_timestamp()+make_interval(secs => ?),
             last_http_status=?,last_error_code=?,updated_at=clock_timestamp()
             WHERE physical_call_id=? AND NOT (remote_status::text = ANY(?::text[]))",
            [
                $delay,
                $httpStatus,
                $error,
                $physical,
                $terminalValues,
            ],
        );
    }

    /**
     * Records an inbound async webhook inside the caller's transaction, enforcing idempotent
     * event deduplication and terminal status immutability.
     *
     * @return array{outcome: 'ignored'|'duplicate'|'buffered'|'updated', physical_call_id: ?string}
     *
     * @throws WebhookBufferUnavailableException When an early webhook cannot be durably buffered in cache
     */
    public function recordWebhook(string $connectionId, string $remoteJobId, string $eventId, AsyncOperationStatus $status): array
    {
        if (! $status->isTerminal()) {
            return ['outcome' => 'ignored', 'physical_call_id' => null];
        }

        $db = $this->db();
        $table = SchemaTables::table('async_operations', $db);
        $normalizedEventId = strtolower($eventId);

        $lookupAndRecord = function () use ($db, $table, $connectionId, $remoteJobId, $normalizedEventId, $status): array {
            $row = ProviderRow::one(
                "SELECT physical_call_id, remote_status, last_webhook_event_id::text AS last_webhook_event_id,
                        webhook_event_ids::text AS webhook_event_ids
                 FROM {$table}
                 WHERE connection_id = ? AND remote_job_id = ?
                 FOR UPDATE",
                [$connectionId, $remoteJobId],
                $db,
            );

            if ($row === null) {
                $pendingSubmission = ProviderRow::one(
                    "SELECT 1 AS found FROM {$table} WHERE connection_id = ? AND remote_job_id IS NULL LIMIT 1",
                    [$connectionId],
                    $db,
                );

                if ($pendingSubmission === null) {
                    return ['outcome' => 'ignored', 'physical_call_id' => null];
                }

                return $this->bufferPendingWebhook($connectionId, $remoteJobId, $normalizedEventId, $status);
            }

            $seenIds = $this->seenEventIds($row);
            $seenMap = array_flip($seenIds);

            if (isset($seenMap[$normalizedEventId])) {
                return ['outcome' => 'duplicate', 'physical_call_id' => $row->string('physical_call_id')];
            }

            $seenIds[] = $normalizedEventId;
            $physical = $row->string('physical_call_id');
            $currentStatus = AsyncOperationStatus::tryFrom($row->string('remote_status'));
            $nextStatus = ($currentStatus !== null && $currentStatus->isTerminal())
                ? $currentStatus->value
                : $status->value;

            $db->update(
                "UPDATE {$table}
                 SET remote_status = ?,
                     next_poll_at = clock_timestamp(),
                     webhook_received_at = clock_timestamp(),
                     last_webhook_event_id = ?::uuid,
                     webhook_event_ids = ?::jsonb,
                     updated_at = clock_timestamp()
                 WHERE physical_call_id = ?",
                [$nextStatus, $normalizedEventId, json_encode($seenIds, JSON_THROW_ON_ERROR), $physical],
            );

            return ['outcome' => 'updated', 'physical_call_id' => $physical];
        };

        $cache = $this->cacheStore();
        if ($cache !== null) {
            $store = $cache->getStore();
            if ($store instanceof LockProvider) {
                /** @var array{outcome: 'ignored'|'duplicate'|'buffered'|'updated', physical_call_id: ?string} $outcome */
                $outcome = ['outcome' => 'ignored', 'physical_call_id' => null];
                $store->lock($this->pendingWebhookLockKey($connectionId, $remoteJobId), 5)
                    ->block(2, static function () use (&$outcome, $lookupAndRecord): void {
                        $outcome = $lookupAndRecord();
                    });

                return $outcome;
            }
        }

        return $lookupAndRecord();
    }

    private function resolveRecoveryMaxHours(): int
    {
        try {
            $provider = $this->routingSettings ?? new ConfigRoutingSettingsProvider($this->options);

            return max(1, $provider->routing()['async_recovery_max_hours']);
        } catch (Throwable) {
            return 24;
        }
    }

    /** @return list<string> */
    private function seenEventIds(ProviderRow $row): array
    {
        $rawIds = json_decode($row->string('webhook_event_ids'), true, flags: JSON_THROW_ON_ERROR);
        $seenIds = is_array($rawIds) ? array_values(array_filter($rawIds, is_string(...))) : [];
        $normalized = array_map(strtolower(...), $seenIds);

        $previousEventId = $row->nullableString('last_webhook_event_id');
        if ($previousEventId !== null) {
            $normalized[] = strtolower($previousEventId);
        }

        return array_values(array_unique($normalized));
    }

    /**
     * @return array{outcome: 'duplicate'|'buffered', physical_call_id: null}
     *
     * @throws WebhookBufferUnavailableException
     */
    private function bufferPendingWebhook(
        string $connectionId,
        string $remoteJobId,
        string $normalizedEventId,
        AsyncOperationStatus $status,
    ): array {
        $cache = $this->cacheStore();
        if ($cache === null) {
            throw new WebhookBufferUnavailableException('Pending webhook buffer cache store is not configured or unavailable.');
        }

        $key = $this->pendingWebhookCacheKey($connectionId, $remoteJobId);

        try {
            $rawExisting = $cache->get($key);
            $existing = is_array($rawExisting) ? $rawExisting : [];
            $rawEventIds = $existing['event_ids'] ?? null;
            $eventIds = is_array($rawEventIds)
                ? array_values(array_unique(array_map(strtolower(...), array_filter($rawEventIds, is_string(...)))))
                : [];

            if (in_array($normalizedEventId, $eventIds, true)) {
                return ['outcome' => 'duplicate', 'physical_call_id' => null];
            }

            $eventIds[] = $normalizedEventId;
            $rawStatus = $existing['status'] ?? null;
            $existingStatus = is_string($rawStatus) ? AsyncOperationStatus::tryFrom($rawStatus) : null;
            $nextStatus = ($existingStatus !== null && $existingStatus->isTerminal()) ? $existingStatus->value : $status->value;
            $rawReceivedAt = $existing['received_at'] ?? null;
            $receivedAt = is_string($rawReceivedAt)
                ? $rawReceivedAt
                : gmdate('Y-m-d\TH:i:s.u\Z');

            $stored = $cache->put($key, [
                'status' => $nextStatus,
                'event_ids' => $eventIds,
                'last_event_id' => $normalizedEventId,
                'received_at' => $receivedAt,
            ], self::PENDING_WEBHOOK_TTL_SECONDS);

            if (! $stored) {
                throw new WebhookBufferUnavailableException('Failed to persist pending webhook in buffer cache store.');
            }
        } catch (WebhookBufferUnavailableException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new WebhookBufferUnavailableException(
                'Pending webhook buffer cache store failed: '.$exception->getMessage(),
                0,
                $exception,
            );
        }

        return ['outcome' => 'buffered', 'physical_call_id' => null];
    }

    private function consumePendingWebhook(string $physical, string $remoteJobId): void
    {
        $cache = $this->cacheStore();
        if ($cache === null) {
            return;
        }

        $db = $this->db();
        $table = SchemaTables::table('async_operations', $db);
        $meta = ProviderRow::one(
            "SELECT connection_id FROM {$table} WHERE physical_call_id = ?",
            [$physical],
            $db,
        );
        if ($meta === null) {
            return;
        }

        $connectionId = $meta->string('connection_id');
        $key = $this->pendingWebhookCacheKey($connectionId, $remoteJobId);
        $store = $cache->getStore();

        $consume = function () use ($db, $table, $cache, $store, $connectionId, $physical, $remoteJobId, $key): void {
            $pending = $cache->get($key);
            if (! is_array($pending)) {
                return;
            }

            $pendingStatus = is_string($pending['status'] ?? null) ? AsyncOperationStatus::tryFrom($pending['status']) : null;
            $pendingEventIds = is_array($pending['event_ids'] ?? null)
                ? array_values(array_unique(array_map(strtolower(...), array_filter($pending['event_ids'], is_string(...)))))
                : [];
            $lastEventId = is_string($pending['last_event_id'] ?? null) ? strtolower($pending['last_event_id']) : ($pendingEventIds !== [] ? end($pendingEventIds) : null);
            $receivedAt = is_string($pending['received_at'] ?? null) ? $pending['received_at'] : gmdate('Y-m-d\TH:i:s.u\Z');

            if ($pendingStatus === null || ! $pendingStatus->isTerminal() || $lastEventId === null) {
                $cache->forget($key);

                return;
            }

            $apply = function () use ($db, $table, $physical, $remoteJobId, $pendingStatus, $pendingEventIds, $lastEventId, $receivedAt): bool {
                $row = ProviderRow::one(
                    "SELECT remote_job_id, remote_status, last_webhook_event_id::text AS last_webhook_event_id,
                            webhook_event_ids::text AS webhook_event_ids
                     FROM {$table}
                     WHERE physical_call_id = ?
                     FOR UPDATE",
                    [$physical],
                    $db,
                );
                if ($row === null || $row->nullableString('remote_job_id') !== $remoteJobId) {
                    return false;
                }

                $existingSeen = $this->seenEventIds($row);
                $newEventIds = array_values(array_diff($pendingEventIds, $existingSeen));
                if ($newEventIds === []) {
                    return true;
                }

                $seenIds = array_values(array_unique([...$existingSeen, ...$pendingEventIds]));
                $currentStatus = AsyncOperationStatus::tryFrom($row->string('remote_status'));
                $nextStatus = ($currentStatus !== null && $currentStatus->isTerminal())
                    ? $currentStatus->value
                    : $pendingStatus->value;

                $updated = $db->update(
                    "UPDATE {$table}
                     SET remote_status = ?,
                         next_poll_at = clock_timestamp(),
                         webhook_received_at = COALESCE(webhook_received_at, ?::timestamptz),
                         last_webhook_event_id = ?::uuid,
                         webhook_event_ids = ?::jsonb,
                         updated_at = clock_timestamp()
                     WHERE physical_call_id = ?",
                    [$nextStatus, $receivedAt, $lastEventId, json_encode($seenIds, JSON_THROW_ON_ERROR), $physical],
                );

                if ($updated === 1) {
                    $this->wake?->wakeForPhysicalCall($physical);

                    return true;
                }

                return false;
            };

            $cleanupApplied = static function () use ($cache, $key, $pendingEventIds): void {
                $current = $cache->get($key);
                if (! is_array($current)) {
                    return;
                }
                $currentEventIds = is_array($current['event_ids'] ?? null)
                    ? array_values(array_unique(array_map(strtolower(...), array_filter($current['event_ids'], is_string(...)))))
                    : [];
                $remainingEventIds = array_values(array_diff($currentEventIds, $pendingEventIds));
                if ($remainingEventIds === []) {
                    $cache->forget($key);

                    return;
                }

                $lastRemaining = end($remainingEventIds);
                $cache->put($key, [
                    'status' => $current['status'] ?? null,
                    'event_ids' => $remainingEventIds,
                    'last_event_id' => $lastRemaining,
                    'received_at' => $current['received_at'] ?? gmdate('Y-m-d\TH:i:s.u\Z'),
                ], self::PENDING_WEBHOOK_TTL_SECONDS);
            };

            if ($db->transactionLevel() > 0) {
                if ($apply()) {
                    $lockKey = $this->pendingWebhookLockKey($connectionId, $remoteJobId);
                    $db->afterCommit(static function () use ($store, $lockKey, $cleanupApplied): void {
                        try {
                            if ($store instanceof LockProvider) {
                                $store->lock($lockKey, 5)->block(2, $cleanupApplied);
                            } else {
                                $cleanupApplied();
                            }
                        } catch (Throwable) {
                            // Best-effort cleanup; webhook_event_ids guarantees idempotency if re-read.
                        }
                    });
                }

                return;
            }

            if ($db->transaction($apply)) {
                try {
                    $cleanupApplied();
                } catch (Throwable) {
                    // Best-effort cleanup; webhook_event_ids guarantees idempotency if re-read.
                }
            }
        };

        if ($store instanceof LockProvider) {
            $store->lock($this->pendingWebhookLockKey($connectionId, $remoteJobId), 5)->block(2, $consume);

            return;
        }

        $consume();
    }

    private function cacheStore(): ?CacheRepository
    {
        if ($this->cacheFactory === null) {
            return null;
        }

        try {
            return $this->cacheFactory->store();
        } catch (Throwable) {
            return null;
        }
    }

    private function pendingWebhookCacheKey(string $connectionId, string $remoteJobId): string
    {
        return 'controllm:pending_webhook:'.sha1($connectionId."\0".$remoteJobId);
    }

    private function pendingWebhookLockKey(string $connectionId, string $remoteJobId): string
    {
        return $this->pendingWebhookCacheKey($connectionId, $remoteJobId).':lock';
    }

    private function db(): Connection
    {
        return DB::connection($this->options->connection);
    }
}
