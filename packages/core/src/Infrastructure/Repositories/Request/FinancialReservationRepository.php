<?php

declare(strict_types=1);

namespace ControLlm\Infrastructure\Repositories\Request;

use ControLlm\Application\Billing\BudgetGuardPolicy;
use ControLlm\Application\Billing\UsdCurrencyConverter;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Configuration\ControLlmOptions;
use ControLlm\Contracts\Settings\RoutingSettingsProvider;
use ControLlm\Database\SchemaTables;
use ControLlm\Domain\Dto\Requests\FinancialAmount;
use ControLlm\Domain\Dto\Requests\ProviderCall;
use ControLlm\Domain\Dto\Requests\UnknownOperationPolicy;
use ControLlm\Errors\OperationDenied;
use ControLlm\Infrastructure\Database\TransactionGuard;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use JsonException;
use LogicException;
use OverflowException;
use Packman\Attributes\Api;
use Ramsey\Uuid\Uuid;

/**
 * Transactional ledger repository for budget accounts, periods, reservations, and settlements.
 */
#[Api(since: '1.0')]
final readonly class FinancialReservationRepository
{
    public function __construct(
        private ControLlmOptions $options = new ControLlmOptions,
        private ?RoutingSettingsProvider $settings = null,
        private BudgetGuardPolicy $budgetPolicy = new BudgetGuardPolicy,
    ) {}

    /** Pre-read only. Authorization revalidates this period under the account/period locks. */
    public function currentPeriod(string $account, string $currency): string
    {
        $db = $this->db();
        $periodsTable = SchemaTables::table('budget_periods', $db);

        return ProviderRow::one(
            "SELECT id FROM {$periodsTable} WHERE account_id=? AND currency=?
             AND period_start<=clock_timestamp() AND period_end>clock_timestamp()",
            [$account, $currency],
            $db,
        )?->string('id') ?? throw new OperationDenied('provider_budget');
    }

    public static function requireTransaction(?Connection $connection = null): void
    {
        $db = $connection ?? DB::connection();
        if ($db->transactionLevel() < 1) {
            throw new LogicException('Financial operation requires caller transaction.');
        }
    }

    public function configureAccount(string $account, string $currency, int $threshold, ?string $hardExposure, string $actor, string $reason): void
    {
        $policy = new UnknownOperationPolicy($threshold, $hardExposure);
        $hardExposure = $policy->hardExposureCap?->value;
        if ($account === '' || preg_match('/^[A-Z]{3}$/D', $currency) !== 1 || $threshold < 1 || ($hardExposure !== null && bccomp($hardExposure, '0', 8) < 0) || $actor === '' || $reason === '') {
            throw new InvalidArgumentException('Invalid audited financial policy.');
        }

        $db = $this->db();
        $budgetAccountsTable = SchemaTables::table('budget_accounts', $db);
        $actionsTable = SchemaTables::table('financial_actions', $db);

        $db->transaction(function () use ($db, $budgetAccountsTable, $actionsTable, $account, $currency, $threshold, $hardExposure, $actor, $reason): void {
            $db->insert(
                "INSERT INTO {$budgetAccountsTable}(account_id,currency,unknown_count_threshold,hard_exposure_cap,policy_actor,policy_reason)
                 VALUES (?,?,?,?,?,?) ON CONFLICT DO NOTHING",
                [$account, $currency, $threshold, $hardExposure, $actor, $reason],
            );
            $locked = $this->lockAccount($account, $currency);
            $version = $locked->int('policy_version') + 1;
            $db->update(
                "UPDATE {$budgetAccountsTable} SET unknown_count_threshold=?,hard_exposure_cap=?,policy_version=?,policy_actor=?,policy_reason=?
                 WHERE account_id=? AND currency=?",
                [$threshold, $hardExposure, $version, $actor, $reason, $account, $currency],
            );
            $db->insert(
                "INSERT INTO {$actionsTable}(id,account_id,currency,action,actor,reason,details,details_schema_version)
                 VALUES (?,?,?,'policy_change',?,?,?::jsonb,1)",
                [
                    (string) Str::uuid(),
                    $account,
                    $currency,
                    $actor,
                    $reason,
                    CanonicalJson::encode([
                        'version' => $version,
                        'unknown_threshold' => $threshold,
                        'hard_exposure_cap' => $hardExposure,
                        'automatic_resend_unknown' => false,
                    ]),
                ],
            );
        });
    }

    public function openPeriod(string $account, string $currency, string $start, string $end, string $cap): string
    {
        $cap = FinancialAmount::normalize($cap);
        if (bccomp($cap, '0', 8) < 0 || strtotime($start) === false || strtotime($end) === false || strtotime($start) >= strtotime($end)) {
            throw new InvalidArgumentException('Invalid budget period.');
        }

        $db = $this->db();
        $periodsTable = SchemaTables::table('budget_periods', $db);

        return $db->transaction(function () use ($db, $periodsTable, $account, $currency, $start, $end, $cap): string {
            $this->lockAccount($account, $currency);
            $existing = ProviderRow::one(
                "SELECT id,cap FROM {$periodsTable} WHERE account_id=? AND currency=? AND period_start=?::timestamptz AND period_end=?::timestamptz",
                [$account, $currency, $start, $end],
                $db,
            );
            if ($existing !== null) {
                if (bccomp($existing->decimal('cap'), $cap, 8) !== 0) {
                    throw new OperationDenied('period_cap_conflict');
                }

                return $existing->string('id');
            }
            if (ProviderRow::one(
                "SELECT id FROM {$periodsTable} WHERE account_id=? AND currency=? AND period_start<?::timestamptz AND period_end>?::timestamptz",
                [$account, $currency, $end, $start],
                $db,
            ) !== null) {
                throw new OperationDenied('overlapping_budget_period');
            }
            $id = (string) Str::uuid();
            $db->insert(
                "INSERT INTO {$periodsTable}(id,account_id,currency,period_start,period_end,cap) VALUES (?,?,?,?::timestamptz,?::timestamptz,?)",
                [$id, $account, $currency, $start, $end, $cap],
            );

            return $id;
        });
    }

    public function lockAccount(string $account, string $currency): ProviderRow
    {
        $db = $this->db();
        TransactionGuard::requireActive('Financial operation', $db);
        $budgetAccountsTable = SchemaTables::table('budget_accounts', $db);

        return ProviderRow::one(
            "SELECT * FROM {$budgetAccountsTable} WHERE account_id=? AND currency=? FOR UPDATE",
            [$account, $currency],
            $db,
        ) ?? throw new OperationDenied('account_policy_missing');
    }

    public function lockPeriod(string $id, string $account, string $currency, ?string $pricingValidUntil = null): ProviderRow
    {
        $db = $this->db();
        TransactionGuard::requireActive('Financial operation', $db);
        $periodsTable = SchemaTables::table('budget_periods', $db);
        $reservationsTable = SchemaTables::table('budget_reservations', $db);
        $callsTable = SchemaTables::table('provider_calls', $db);

        return ProviderRow::one(
            "SELECT p.*, period_start<=clock_timestamp() AND period_end>clock_timestamp() AS current,
                (?::timestamptz IS NULL OR ?::timestamptz > clock_timestamp()) AS pricing_current,
                CASE WHEN ?::timestamptz IS NOT NULL THEN GREATEST(cap-spent-reserved-COALESCE((
                    SELECT sum(c.cost_actual-r.settled_amount) FROM {$reservationsTable} r
                    JOIN {$callsTable} c ON c.physical_call_id=r.operation_id
                    WHERE r.period_id=p.id AND r.state='settled' AND c.cost_actual>r.settled_amount
                ),0),0)::numeric(24,8) END AS available
                FROM {$periodsTable} p WHERE id=? AND account_id=? AND currency=? FOR UPDATE",
            [$pricingValidUntil, $pricingValidUntil, $pricingValidUntil, $id, $account, $currency],
            $db,
        ) ?? throw new OperationDenied('budget_period_missing');
    }

    public function assertSendEligible(ProviderRow $account, string $newExposure, bool $alreadyReserved = false): void
    {
        $db = $this->db();
        TransactionGuard::requireActive('Financial operation', $db);
        $newExposure = FinancialAmount::normalize($newExposure);
        $bindings = [$account->string('account_id'), $account->string('currency')];

        $requestsTable = SchemaTables::table('provider_requests', $db);
        $callsTable = SchemaTables::table('provider_calls', $db);
        $reservationsTable = SchemaTables::table('budget_reservations', $db);
        $periodsTable = SchemaTables::table('budget_periods', $db);
        $accountsTable = SchemaTables::table('accounts', $db);
        $billingModeSql = self::billingModeSql($accountsTable, 'q', 'r');

        $unknownExposure = ProviderRow::one(
            "SELECT COALESCE(sum(r.upper_bound),0) AS amount FROM {$requestsTable} q
             JOIN {$callsTable} c ON c.logical_request_id=q.logical_request_id
             JOIN {$reservationsTable} r ON r.id=c.reservation_id JOIN {$periodsTable} p ON p.id=r.period_id
             WHERE p.account_id=? AND p.currency=? AND r.state='reserved' AND q.state IN ('unknown','abandoned_unknown')
               AND ({$billingModeSql}) IS DISTINCT FROM 'subscription_quota'",
            $bindings,
            $db,
        )?->decimal('amount') ?? '0';

        $budgetSettings = $this->budgetPolicy->resolve($this->settings);
        $unknownExposureCap = FinancialAmount::normalize($budgetSettings['unknown_exposure_cap_usd']);
        $unknownExposureUsd = UsdCurrencyConverter::toUsdDecimal(
            $unknownExposure,
            $account->string('currency'),
            $budgetSettings['usd_to_rub_rate'],
        );

        if (bccomp($newExposure, '0', 8) > 0 && bccomp($unknownExposure, '0', 8) > 0) {
            if ($unknownExposureUsd === null || bccomp($unknownExposureUsd, $unknownExposureCap, 8) >= 0) {
                throw new OperationDenied('account_unknown_hold');
            }
        }

        $exposure = ProviderRow::one(
            "SELECT COALESCE(sum(r.upper_bound),0) AS amount FROM {$reservationsTable} r
             JOIN {$callsTable} c ON c.reservation_id=r.id
             JOIN {$requestsTable} q ON q.logical_request_id=c.logical_request_id
             JOIN {$periodsTable} p ON p.id=r.period_id
             WHERE p.account_id=? AND p.currency=? AND r.state='reserved'
               AND ({$billingModeSql}) IS DISTINCT FROM 'subscription_quota'",
            $bindings,
            $db,
        )?->decimal('amount') ?? '0';

        $hardCap = $account->nullableString('hard_exposure_cap');
        $hardCap = $hardCap === null ? null : FinancialAmount::normalize($hardCap);
        if ($hardCap !== null && bccomp(bcadd($exposure, $alreadyReserved ? '0' : $newExposure, 8), $hardCap, 8) > 0) {
            throw new OperationDenied('account_exposure_hold');
        }
    }

    public function settleLocked(ProviderCall $call, string $amount, ?string $verifiedReceiptHash = null): void
    {
        $db = $this->db();
        $amount = FinancialAmount::normalize($amount);
        TransactionGuard::requireActive('Financial operation', $db);

        $isSubscription = $call->context->billingMode === 'subscription_quota'
            || ($call->context->options['billing_mode'] ?? null) === 'subscription_quota';
        if ($isSubscription && bccomp($amount, '0', 8) > 0) {
            throw new OperationDenied('subscription_quota_monetary_charge_prohibited');
        }

        $receiptHash = $call->claimed && $verifiedReceiptHash !== null && preg_match('/^[a-f0-9]{64}$/D', $verifiedReceiptHash) === 1
            ? $verifiedReceiptHash : null;
        $overdraft = bccomp($amount, $call->upperBound, 8) > 0;
        if ($overdraft && $receiptHash === null) {
            throw new OperationDenied('usage_exceeds_reserved_bound');
        }

        $settled = $overdraft ? $call->upperBound : $amount;
        $reservationsTable = SchemaTables::table('budget_reservations', $db);
        $actionsTable = SchemaTables::table('financial_actions', $db);
        $periodsTable = SchemaTables::table('budget_periods', $db);

        $row = ProviderRow::one(
            "SELECT state,settled_amount,operation_id,period_id,upper_bound,pricing_snapshot::text AS pricing_snapshot FROM {$reservationsTable} WHERE id=? FOR UPDATE",
            [$call->authorization->reservationId],
            $db,
        ) ?? throw new LogicException('Missing reservation.');

        if ($row->string('operation_id') !== $call->authorization->physicalCallId
            || $row->string('period_id') !== $call->periodId
            || bccomp($row->decimal('upper_bound'), $call->upperBound, 8) !== 0) {
            throw new OperationDenied('reservation_identity_mismatch');
        }

        $snapshotMeta = self::decodeSnapshotMeta($row->string('pricing_snapshot'));
        $catalogAccountId = $call->catalogAccountId
            ?? $call->context->catalogAccountId
            ?? self::snapshotCatalogAccountId($snapshotMeta);
        $fxRate = self::snapshotFxRate($snapshotMeta)
            ?? UsdCurrencyConverter::formatRate($this->budgetPolicy->resolve($this->settings)['usd_to_rub_rate']);

        if ($row->string('state') === 'settled') {
            $previous = $row->decimal('settled_amount');
            $periodRow = ProviderRow::one(
                "SELECT cap,spent,reserved FROM {$periodsTable} WHERE id=? FOR UPDATE",
                [$call->periodId],
                $db,
            ) ?? throw new OperationDenied('budget_period_missing');

            $maxAllowedInPeriod = bcadd(
                bcsub(bcsub($periodRow->decimal('cap'), $periodRow->decimal('spent'), 8), $periodRow->decimal('reserved'), 8),
                $previous,
                8,
            );
            if (bccomp($maxAllowedInPeriod, '0', 8) < 0) {
                $maxAllowedInPeriod = '0.00000000';
            }
            $effectiveSettled = bccomp($settled, $maxAllowedInPeriod, 8) > 0 ? $maxAllowedInPeriod : $settled;
            $hasEffectiveOverdraft = bccomp($amount, $effectiveSettled, 8) > 0;

            if (bccomp($previous, $effectiveSettled, 8) !== 0 || $hasEffectiveOverdraft) {
                if ($receiptHash === null
                    || ProviderRow::one(
                        "SELECT id FROM {$actionsTable} WHERE physical_call_id=? AND action IN ('conservative_settlement', 'release_stale_unknown_reserve')",
                        [$call->authorization->physicalCallId],
                        $db,
                    ) === null) {
                    throw new OperationDenied('settlement_conflict');
                }
                $auditId = (string) Uuid::uuid5(Uuid::NAMESPACE_URL, 'llm-receipt-settlement:'.$call->authorization->physicalCallId.':'.$receiptHash);
                $alreadyReconciled = ProviderRow::one("SELECT id FROM {$actionsTable} WHERE id=?", [$auditId], $db) !== null;
                $this->auditReceiptSettlement(call: $call, hash: $receiptHash, previous: $previous, settled: $effectiveSettled, actual: $amount);
                if (! $alreadyReconciled) {
                    if (bccomp($previous, $effectiveSettled, 8) !== 0) {
                        $db->update("UPDATE {$periodsTable} SET spent=GREATEST(0, spent-?+?) WHERE id=?", [$previous, $effectiveSettled, $call->periodId]);
                        $db->update("UPDATE {$reservationsTable} SET settled_amount=? WHERE id=?", [$effectiveSettled, $call->authorization->reservationId]);
                    }
                    $resolvedTargetId = $this->resolveCatalogAccountTargetId($call->context->account, $catalogAccountId);
                    if ($resolvedTargetId !== null) {
                        $prevMicros = self::toCatalogUsdMicros($previous, $call->currency, $fxRate, ceil: false);
                        $actualMicros = self::toCatalogUsdMicros($amount, $call->currency, $fxRate, ceil: false);
                        $this->applyCatalogAccountSettlement(
                            catalogAccountId: $resolvedTargetId,
                            releaseReservedMicros: 0,
                            subSpentMicros: $prevMicros,
                            addSpentMicros: $actualMicros,
                        );
                    }
                }
            }

            return;
        }

        if ($row->string('state') !== 'reserved') {
            throw new OperationDenied('invalid_reservation_state');
        }
        if ($overdraft) {
            $this->auditReceiptSettlement(call: $call, hash: $receiptHash, previous: null, settled: $settled, actual: $amount);
        }

        $db->update("UPDATE {$periodsTable} SET reserved=reserved-?,spent=spent+? WHERE id=?", [$call->upperBound, $settled, $call->periodId]);
        $db->update("UPDATE {$reservationsTable} SET state='settled',settled_amount=? WHERE id=?", [$settled, $call->authorization->reservationId]);

        $resolvedTargetId = $this->resolveCatalogAccountTargetId($call->context->account, $catalogAccountId);
        if ($resolvedTargetId !== null) {
            $releaseReservedMicros = self::snapshotReservedUsdMicros($snapshotMeta)
                ?? self::toCatalogUsdMicros(FinancialAmount::normalize($call->upperBound), $call->currency, $fxRate, ceil: true);
            $actualMicros = self::toCatalogUsdMicros($amount, $call->currency, $fxRate, ceil: false);
            $this->applyCatalogAccountSettlement(
                catalogAccountId: $resolvedTargetId,
                releaseReservedMicros: $releaseReservedMicros,
                subSpentMicros: 0,
                addSpentMicros: $actualMicros,
            );
        }
    }

    /**
     * Releases an `unknown` call's reservation with zero settlement, moving period and catalog account
     * balances by atomic deltas rather than snapshot overwrites.
     *
     * @return numeric-string|null
     */
    public function releaseUnknownLocked(ProviderCall $call): ?string
    {
        $db = $this->db();
        TransactionGuard::requireActive('Financial operation', $db);
        $reservationsTable = SchemaTables::table('budget_reservations', $db);
        $periodsTable = SchemaTables::table('budget_periods', $db);

        $row = ProviderRow::one(
            "SELECT state,operation_id,period_id,upper_bound,pricing_snapshot::text AS pricing_snapshot FROM {$reservationsTable} WHERE id=? FOR UPDATE",
            [$call->authorization->reservationId],
            $db,
        ) ?? throw new LogicException('Missing reservation.');

        if ($row->string('operation_id') !== $call->authorization->physicalCallId
            || $row->string('period_id') !== $call->periodId
            || bccomp($row->decimal('upper_bound'), $call->upperBound, 8) !== 0) {
            throw new OperationDenied('reservation_identity_mismatch');
        }
        if ($row->string('state') !== 'reserved') {
            return null;
        }

        $bound = FinancialAmount::normalize($call->upperBound);
        $db->update("UPDATE {$periodsTable} SET reserved=GREATEST(0, reserved-?) WHERE id=?", [$bound, $call->periodId]);
        $db->update("UPDATE {$reservationsTable} SET state='settled',settled_amount=0 WHERE id=?", [$call->authorization->reservationId]);

        $snapshotMeta = self::decodeSnapshotMeta($row->string('pricing_snapshot'));
        $catalogAccountId = $call->catalogAccountId
            ?? $call->context->catalogAccountId
            ?? self::snapshotCatalogAccountId($snapshotMeta);
        $resolvedTargetId = $this->resolveCatalogAccountTargetId($call->context->account, $catalogAccountId);
        if ($resolvedTargetId !== null) {
            $fxRate = self::snapshotFxRate($snapshotMeta)
                ?? UsdCurrencyConverter::formatRate($this->budgetPolicy->resolve($this->settings)['usd_to_rub_rate']);
            $releaseReservedMicros = self::snapshotReservedUsdMicros($snapshotMeta)
                ?? self::toCatalogUsdMicros($bound, $call->currency, $fxRate, ceil: true);

            $this->applyCatalogAccountSettlement(
                catalogAccountId: $resolvedTargetId,
                releaseReservedMicros: $releaseReservedMicros,
                subSpentMicros: 0,
                addSpentMicros: 0,
            );
        }

        return $bound;
    }

    private function resolveCatalogAccountTargetId(string $budgetAccountId, ?string $catalogAccountId): ?string
    {
        if ($catalogAccountId !== null && Str::isUuid($catalogAccountId)) {
            return $catalogAccountId;
        }

        $db = $this->db();
        $accountsTable = SchemaTables::table('accounts', $db);
        $rows = ProviderRow::all(
            "SELECT id::text AS id FROM {$accountsTable} WHERE budget_account_id = ? ORDER BY id LIMIT 2",
            [$budgetAccountId],
            $db,
        );

        return count($rows) === 1 ? $rows[0]->string('id') : null;
    }

    private function applyCatalogAccountSettlement(
        string $catalogAccountId,
        int $releaseReservedMicros,
        int $subSpentMicros,
        int $addSpentMicros,
    ): void {
        if ($releaseReservedMicros === 0 && $subSpentMicros === 0 && $addSpentMicros === 0) {
            return;
        }

        $db = $this->db();
        $accountsTable = SchemaTables::table('accounts', $db);

        $db->update(
            "UPDATE {$accountsTable} SET ledger_reserved_micros = GREATEST(0, ledger_reserved_micros - ?), ledger_spent_micros = GREATEST(0, ledger_spent_micros - ? + ?), updated_at = clock_timestamp() WHERE id = ?",
            [$releaseReservedMicros, $subSpentMicros, $addSpentMicros, $catalogAccountId],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function decodeSnapshotMeta(string $json): array
    {
        try {
            $decoded = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [];
        }

        if (! is_array($decoded)) {
            return [];
        }

        /** @var array<string, mixed> $meta */
        $meta = [];
        foreach ($decoded as $key => $value) {
            if (is_string($key)) {
                $meta[$key] = $value;
            }
        }

        return $meta;
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private static function snapshotCatalogAccountId(array $meta): ?string
    {
        $id = $meta['catalog_account_id'] ?? null;

        return is_string($id) && Str::isUuid($id) ? $id : null;
    }

    /**
     * @param  array<string, mixed>  $meta
     * @return numeric-string|null
     */
    private static function snapshotFxRate(array $meta): ?string
    {
        $raw = $meta['usd_to_rub_rate'] ?? null;

        return is_string($raw) ? UsdCurrencyConverter::parseRateString($raw) : null;
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private static function snapshotReservedUsdMicros(array $meta): ?int
    {
        $raw = $meta['reserved_usd_micros'] ?? null;

        return is_int($raw) && $raw >= 0 ? $raw : null;
    }

    /**
     * @param  numeric-string  $amount
     * @param  numeric-string|null  $fxRate
     */
    private static function toCatalogUsdMicros(string $amount, string $currency, ?string $fxRate, bool $ceil): int
    {
        $normalized = FinancialAmount::normalize($amount);
        if (bccomp($normalized, '0', 8) === 0) {
            return 0;
        }

        $micros = UsdCurrencyConverter::toUsdMicros($normalized, $currency, $fxRate ?? '', ceil: $ceil);
        if ($micros === null) {
            throw new OperationDenied('unsupported_currency_conversion');
        }
        if (bccomp($micros, (string) PHP_INT_MAX, 0) > 0) {
            throw new OverflowException('Converted microUSD amount exceeds 64-bit integer range.');
        }

        return (int) $micros;
    }

    private static function billingModeSql(string $accountsTable, string $requestAlias, string $reservationAlias): string
    {
        $catalogIdExpr = "COALESCE(NULLIF({$requestAlias}.context_json->>'catalog_account_id', ''), NULLIF({$reservationAlias}.pricing_snapshot->>'catalog_account_id', ''))";

        return "COALESCE(
            NULLIF({$requestAlias}.context_json->>'billing_mode', ''),
            NULLIF({$requestAlias}.context_json->'options'->>'billing_mode', ''),
            (
                SELECT a.billing_mode
                FROM {$accountsTable} a
                WHERE {$catalogIdExpr} ~ '^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$'
                  AND a.id = ({$catalogIdExpr})::uuid
                LIMIT 1
            )
        )";
    }

    /**
     * @param  numeric-string  $settled
     * @param  numeric-string  $actual
     */
    private function auditReceiptSettlement(ProviderCall $call, string $hash, ?string $previous, string $settled, string $actual): void
    {
        $db = $this->db();
        $actionsTable = SchemaTables::table('financial_actions', $db);
        $overdraft = bcsub($actual, $settled, 8);
        $hasOverdraft = bccomp($overdraft, '0', 8) > 0;

        $db->insert(
            "INSERT INTO {$actionsTable}(id,account_id,currency,physical_call_id,action,actor,reason,details,details_schema_version)
             VALUES (?,?,?,?,'receipt_reconciliation','verified_receipt',?,?::jsonb,1) ON CONFLICT(id) DO NOTHING",
            [
                (string) Uuid::uuid5(Uuid::NAMESPACE_URL, 'llm-receipt-settlement:'.$call->authorization->physicalCallId.':'.$hash),
                $call->context->account,
                $call->currency,
                $call->authorization->physicalCallId,
                $hasOverdraft ? 'Verified receipt exceeded reservation bound' : 'Resolve conservative settlement with exact receipt',
                CanonicalJson::encode([
                    'receipt_sha256' => $hash,
                    'previous_amount' => $previous,
                    'settled_amount' => $settled,
                    'actual_amount' => $actual,
                    'overdraft_amount' => $overdraft,
                    'original_period_id' => $call->periodId,
                ]),
            ],
        );
    }

    private function db(): Connection
    {
        return DB::connection($this->options->connection);
    }
}
