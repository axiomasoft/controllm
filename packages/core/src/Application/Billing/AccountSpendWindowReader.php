<?php

declare(strict_types=1);

namespace ControLlm\Application\Billing;

use Carbon\CarbonImmutable;
use ControLlm\Configuration\ControLlmOptions;
use ControLlm\Contracts\Settings\RoutingSettingsProvider;
use ControLlm\Database\SchemaTables;
use ControLlm\Domain\Dto\Requests\CostMath;
use ControLlm\Domain\Dto\Requests\FinancialAmount;
use ControLlm\Errors\CurrencyConversionUnavailableException;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Packman\Attributes\Api;

/**
 * Queries spend and exposure windows from the durable LLM financial ledger using exact BCMath (zero floats).
 */
#[Api(since: '1.0')]
final readonly class AccountSpendWindowReader
{
    public function __construct(
        private ControLlmOptions $options = new ControLlmOptions,
        private ?RoutingSettingsProvider $settings = null,
        private BudgetGuardPolicy $budgetPolicy = new BudgetGuardPolicy,
    ) {}

    /**
     * Checks whether a fail-closed `{$p}budget_accounts` policy row exists for the given budget account.
     */
    public function hasBudgetAccount(string $budgetAccountId): bool
    {
        if (trim($budgetAccountId) === '') {
            return false;
        }

        $db = $this->db();
        $budgetAccountsTable = SchemaTables::table('budget_accounts', $db);

        return $db->selectOne(
            "SELECT 1 FROM {$budgetAccountsTable} WHERE account_id = ? LIMIT 1",
            [$budgetAccountId],
        ) !== null;
    }

    /**
     * @return numeric-string|null
     */
    public function accountRemainingMicros(LlmAccount $account): ?string
    {
        if ($account->billing_mode === 'subscription_quota' || $account->credit_deposited_micros === null) {
            return null;
        }

        $db = $this->db();
        $periodsTable = SchemaTables::table('budget_periods', $db);
        $callsTable = SchemaTables::table('provider_calls', $db);
        $requestsTable = SchemaTables::table('provider_requests', $db);
        $reservationsTable = SchemaTables::table('budget_reservations', $db);
        $accountsTable = SchemaTables::table('accounts', $db);
        $subBillingModeExpr = self::billingModeSql($accountsTable, 'q', 'r');

        $deposited = (string) $account->credit_deposited_micros;
        $ledgerSpent = (string) $account->ledger_spent_micros;
        $reportedSpent = (string) ($account->provider_reported_spent_micros ?? 0);
        $ledgerReserved = (string) $account->ledger_reserved_micros;

        $periodRows = $db->select(
            "SELECT p.currency,
                    GREATEST(0, COALESCE(SUM(p.spent), 0) - COALESCE((
                        SELECT SUM(COALESCE(r.settled_amount, 0))
                        FROM {$callsTable} c
                        JOIN {$requestsTable} q ON q.logical_request_id = c.logical_request_id
                        JOIN {$reservationsTable} r ON r.id = c.reservation_id
                        JOIN {$periodsTable} p2 ON p2.id = r.period_id
                        WHERE p2.account_id = ? AND p2.currency = p.currency
                          AND r.state = 'settled'
                          AND ({$subBillingModeExpr}) = 'subscription_quota'
                    ), 0))::numeric(24,8) AS spent,
                    GREATEST(0, COALESCE(SUM(p.reserved), 0) - COALESCE((
                        SELECT SUM(r.upper_bound)
                        FROM {$callsTable} c
                        JOIN {$requestsTable} q ON q.logical_request_id = c.logical_request_id
                        JOIN {$reservationsTable} r ON r.id = c.reservation_id
                        JOIN {$periodsTable} p2 ON p2.id = r.period_id
                        WHERE p2.account_id = ? AND p2.currency = p.currency
                          AND r.state = 'reserved'
                          AND ({$subBillingModeExpr}) = 'subscription_quota'
                    ), 0))::numeric(24,8) AS reserved
             FROM {$periodsTable} p
             WHERE p.account_id = ?
             GROUP BY p.currency",
            [$account->budget_account_id, $account->budget_account_id, $account->budget_account_id],
        );

        $periodSpent = $this->rowsAmountToUsdMicros($periodRows, 'spent', ceil: false);
        $periodReserved = $this->rowsAmountToUsdMicros($periodRows, 'reserved', ceil: true);

        $openReservedRows = $db->select(
            "SELECT p.currency, COALESCE(SUM(r.upper_bound), 0)::numeric(24,8) AS amount
             FROM {$callsTable} c
             JOIN {$requestsTable} q ON q.logical_request_id = c.logical_request_id
             JOIN {$reservationsTable} r ON r.id = c.reservation_id
             JOIN {$periodsTable} p ON p.id = r.period_id
             WHERE c.account_id = ?
               AND r.state = 'reserved'
               AND c.outcome IS DISTINCT FROM 'not_sent'
               AND ({$subBillingModeExpr}) IS DISTINCT FROM 'subscription_quota'
             GROUP BY p.currency",
            [$account->budget_account_id],
        );
        $openReserved = $this->rowsAmountToUsdMicros($openReservedRows, 'amount', ceil: true);

        $spent = self::maxNumeric($ledgerSpent, $reportedSpent, $periodSpent);
        $reserved = self::maxNumeric($ledgerReserved, $periodReserved, $openReserved);

        $remaining = bcsub(bcsub($deposited, $spent, 0), $reserved, 0);

        return bccomp($remaining, '0', 0) > 0 ? $remaining : '0';
    }

    /**
     * @return numeric-string
     */
    public function accountDailySpentMicros(LlmAccount $account, CarbonImmutable $now): string
    {
        $nowUtc = $now->utc();
        $dayStart = $nowUtc->startOfDay();
        $ledgerTotal = $this->sumCallsMicros($account->budget_account_id, $dayStart, $nowUtc);
        $unsentReserved = $this->sumUnsentReservedMicros($account->budget_account_id);

        $best = $ledgerTotal;
        foreach ($account->quotaSnapshots as $snapshot) {
            if ($snapshot->daily_budget_used_micros === null) {
                continue;
            }
            $snapshotAt = ($snapshot->probed_at ?? $snapshot->synced_at)->utc();
            if ($snapshotAt->lt($dayStart) || $snapshotAt->gt($nowUtc)) {
                continue;
            }

            $snapshotUsed = (string) $snapshot->daily_budget_used_micros;
            $incurredAtSnapshot = $this->sumSentOrClaimedMicros($account->budget_account_id, $dayStart, $snapshotAt, inclusiveStart: true);
            $incurredAfterSnapshot = $this->sumSentOrClaimedMicros($account->budget_account_id, $snapshotAt, $nowUtc, inclusiveStart: false);

            $reconciledAtSnapshot = bccomp($incurredAtSnapshot, $snapshotUsed, 0) >= 0 ? $incurredAtSnapshot : $snapshotUsed;
            $candidateTotal = bcadd(bcadd($reconciledAtSnapshot, $incurredAfterSnapshot, 0), $unsentReserved, 0);

            if (bccomp($candidateTotal, $best, 0) > 0) {
                $best = $candidateTotal;
            }
        }

        return $best;
    }

    /**
     * @return numeric-string
     */
    public function globalDailySpentMicros(CarbonImmutable $now): string
    {
        $dayStart = $now->utc()->startOfDay();

        return $this->sumCallsMicros(null, $dayStart, $now->utc());
    }

    /**
     * @return numeric-string
     */
    public function accountTenMinSpentMicros(LlmAccount $account, CarbonImmutable $now): string
    {
        $from = $now->utc()->subMinutes(10);

        return $this->sumCallsMicros($account->budget_account_id, $from, $now->utc());
    }

    /**
     * @return numeric-string
     */
    public function accountHourlySpentMicros(LlmAccount $account, CarbonImmutable $now): string
    {
        $from = $now->utc()->subHour();

        return $this->sumCallsMicros($account->budget_account_id, $from, $now->utc());
    }

    /**
     * @return numeric-string
     */
    public function accountWindowLedgerSpentMicros(LlmAccount $account, CarbonImmutable $from, CarbonImmutable $to): string
    {
        return $this->sumCallsMicros($account->budget_account_id, $from->utc(), $to->utc(), settledOnly: true);
    }

    /**
     * @return list<array{account_id: string, currency: string, amount_micros: numeric-string}>
     */
    public function unknownExposureByAccountCurrency(): array
    {
        $db = $this->db();
        $requestsTable = SchemaTables::table('provider_requests', $db);
        $callsTable = SchemaTables::table('provider_calls', $db);
        $reservationsTable = SchemaTables::table('budget_reservations', $db);
        $periodsTable = SchemaTables::table('budget_periods', $db);
        $accountsTable = SchemaTables::table('accounts', $db);
        $billingModeSql = self::billingModeSql($accountsTable, 'q', 'r');

        $rows = $db->select(<<<SQL
            SELECT p.account_id, p.currency, COALESCE(SUM(r.upper_bound), 0)::numeric(24,8) AS amount
            FROM {$requestsTable} q
            JOIN {$callsTable} c ON c.logical_request_id = q.logical_request_id
            JOIN {$reservationsTable} r ON r.id = c.reservation_id
            JOIN {$periodsTable} p ON p.id = r.period_id
            WHERE r.state = 'reserved'
              AND q.state IN ('unknown', 'abandoned_unknown')
              AND ({$billingModeSql}) IS DISTINCT FROM 'subscription_quota'
            GROUP BY p.account_id, p.currency
            ORDER BY p.account_id, p.currency
        SQL);

        $result = [];
        foreach ($rows as $row) {
            if (! is_object($row) || ! is_string($row->account_id ?? null) || ! is_string($row->currency ?? null)) {
                continue;
            }
            $native = isset($row->amount) && is_string($row->amount)
                ? FinancialAmount::normalize($row->amount)
                : '0.00000000';

            $result[] = [
                'account_id' => $row->account_id,
                'currency' => $row->currency,
                'amount_micros' => CostMath::divideCeilStr(bcmul($native, '1000000', 8), '1'),
            ];
        }

        return $result;
    }

    /**
     * Converts a decimal amount in $currency to USD (8 decimal places) using $usdToRubRate for RUB.
     *
     * @param  numeric-string  $amount
     * @return numeric-string|null
     */
    public static function normalizeAmountToUsd(string $amount, string $currency, float $usdToRubRate): ?string
    {
        return UsdCurrencyConverter::toUsdDecimal($amount, $currency, $usdToRubRate);
    }

    /**
     * Authoritative settled + in-flight reserved spend for an arbitrary host spend scope key.
     *
     * @return numeric-string
     */
    public function scopeSpentMicros(string $spendScopeKey): string
    {
        $db = $this->db();
        $callScopesTable = SchemaTables::table('call_scopes', $db);
        $callsTable = SchemaTables::table('provider_calls', $db);
        $requestsTable = SchemaTables::table('provider_requests', $db);
        $reservationsTable = SchemaTables::table('budget_reservations', $db);
        $periodsTable = SchemaTables::table('budget_periods', $db);
        $accountsTable = SchemaTables::table('accounts', $db);
        $billingModeSql = self::billingModeSql($accountsTable, 'q', 'r');

        $rows = $db->select(<<<SQL
            SELECT p.currency,
                   COALESCE(SUM(CASE WHEN c.cost_actual IS NOT NULL OR r.state <> 'reserved' THEN COALESCE(c.cost_actual, r.settled_amount, 0) ELSE 0 END), 0)::numeric(24,8) AS settled_amount,
                   COALESCE(SUM(CASE WHEN c.cost_actual IS NULL AND r.state = 'reserved' THEN r.upper_bound ELSE 0 END), 0)::numeric(24,8) AS reserved_amount
            FROM {$callScopesTable} s
            JOIN {$callsTable} c ON c.physical_call_id = s.physical_call_id
            JOIN {$requestsTable} q ON q.logical_request_id = c.logical_request_id
            JOIN {$reservationsTable} r ON r.id = c.reservation_id
            JOIN {$periodsTable} p ON p.id = r.period_id
            WHERE s.spend_scope_key = ?
              AND c.outcome IS DISTINCT FROM 'not_sent'
              AND ({$billingModeSql}) IS DISTINCT FROM 'subscription_quota'
            GROUP BY p.currency
        SQL, [$spendScopeKey]);

        return $this->rowsMixedAmountsToUsdMicros($rows);
    }

    /**
     * @return numeric-string
     */
    private function sumSentOrClaimedMicros(string $budgetAccountId, CarbonImmutable $from, CarbonImmutable $to, bool $inclusiveStart): string
    {
        $db = $this->db();
        $callsTable = SchemaTables::table('provider_calls', $db);
        $requestsTable = SchemaTables::table('provider_requests', $db);
        $reservationsTable = SchemaTables::table('budget_reservations', $db);
        $periodsTable = SchemaTables::table('budget_periods', $db);
        $accountsTable = SchemaTables::table('accounts', $db);
        $billingModeSql = self::billingModeSql($accountsTable, 'q', 'r');
        $startOp = $inclusiveStart ? '>=' : '>';

        $rows = $db->select(<<<SQL
            SELECT p.currency,
                   COALESCE(SUM(CASE WHEN c.cost_actual IS NOT NULL OR r.state <> 'reserved' THEN COALESCE(c.cost_actual, r.settled_amount, 0) ELSE 0 END), 0)::numeric(24,8) AS settled_amount,
                   COALESCE(SUM(CASE WHEN c.cost_actual IS NULL AND r.state = 'reserved' THEN r.upper_bound ELSE 0 END), 0)::numeric(24,8) AS reserved_amount
            FROM {$callsTable} c
            JOIN {$requestsTable} q ON q.logical_request_id = c.logical_request_id
            JOIN {$reservationsTable} r ON r.id = c.reservation_id
            JOIN {$periodsTable} p ON p.id = r.period_id
            WHERE c.account_id = ?
              AND COALESCE(c.sent_at, c.send_claimed_at) {$startOp} ?::timestamptz
              AND COALESCE(c.sent_at, c.send_claimed_at) <= ?::timestamptz
              AND c.outcome IS DISTINCT FROM 'not_sent'
              AND ({$billingModeSql}) IS DISTINCT FROM 'subscription_quota'
            GROUP BY p.currency
        SQL, [
            $budgetAccountId,
            $from->format('Y-m-d H:i:s.uP'),
            $to->format('Y-m-d H:i:s.uP'),
        ]);

        return $this->rowsMixedAmountsToUsdMicros($rows);
    }

    /**
     * @return numeric-string
     */
    private function sumUnsentReservedMicros(string $budgetAccountId): string
    {
        $db = $this->db();
        $callsTable = SchemaTables::table('provider_calls', $db);
        $requestsTable = SchemaTables::table('provider_requests', $db);
        $reservationsTable = SchemaTables::table('budget_reservations', $db);
        $periodsTable = SchemaTables::table('budget_periods', $db);
        $accountsTable = SchemaTables::table('accounts', $db);
        $billingModeSql = self::billingModeSql($accountsTable, 'q', 'r');

        $rows = $db->select(<<<SQL
            SELECT p.currency, COALESCE(SUM(r.upper_bound), 0)::numeric(24,8) AS amount
            FROM {$callsTable} c
            JOIN {$requestsTable} q ON q.logical_request_id = c.logical_request_id
            JOIN {$reservationsTable} r ON r.id = c.reservation_id
            JOIN {$periodsTable} p ON p.id = r.period_id
            WHERE c.account_id = ?
              AND COALESCE(c.sent_at, c.send_claimed_at) IS NULL
              AND r.state = 'reserved'
              AND c.outcome IS DISTINCT FROM 'not_sent'
              AND ({$billingModeSql}) IS DISTINCT FROM 'subscription_quota'
            GROUP BY p.currency
        SQL, [$budgetAccountId]);

        return $this->rowsAmountToUsdMicros($rows, 'amount', ceil: true);
    }

    /**
     * @return numeric-string
     */
    private function sumCallsMicros(?string $budgetAccountId, CarbonImmutable $from, CarbonImmutable $to, bool $settledOnly = false): string
    {
        $db = $this->db();
        $callsTable = SchemaTables::table('provider_calls', $db);
        $requestsTable = SchemaTables::table('provider_requests', $db);
        $reservationsTable = SchemaTables::table('budget_reservations', $db);
        $periodsTable = SchemaTables::table('budget_periods', $db);
        $accountsTable = SchemaTables::table('accounts', $db);
        $billingModeSql = self::billingModeSql($accountsTable, 'q', 'r');

        $selectExpr = $settledOnly
            ? 'COALESCE(SUM(COALESCE(c.cost_actual, r.settled_amount, 0)), 0)::numeric(24,8) AS settled_amount, 0::numeric(24,8) AS reserved_amount'
            : "COALESCE(SUM(CASE WHEN c.cost_actual IS NOT NULL OR r.state <> 'reserved' THEN COALESCE(c.cost_actual, r.settled_amount, 0) ELSE 0 END), 0)::numeric(24,8) AS settled_amount,
               COALESCE(SUM(CASE WHEN c.cost_actual IS NULL AND r.state = 'reserved' THEN r.upper_bound ELSE 0 END), 0)::numeric(24,8) AS reserved_amount";

        $timeClause = $settledOnly
            ? 'COALESCE(c.sent_at, c.send_claimed_at) >= ?::timestamptz
               AND COALESCE(c.sent_at, c.send_claimed_at) <= ?::timestamptz
               AND r.state = \'settled\''
            : '((COALESCE(c.sent_at, c.send_claimed_at) >= ?::timestamptz
                 AND COALESCE(c.sent_at, c.send_claimed_at) <= ?::timestamptz)
                OR (COALESCE(c.sent_at, c.send_claimed_at) IS NULL AND r.state = \'reserved\'))';

        $sql = "SELECT p.currency, {$selectExpr}
                FROM {$callsTable} c
                JOIN {$requestsTable} q ON q.logical_request_id = c.logical_request_id
                JOIN {$reservationsTable} r ON r.id = c.reservation_id
                JOIN {$periodsTable} p ON p.id = r.period_id
                WHERE {$timeClause}
                  AND c.outcome IS DISTINCT FROM 'not_sent'
                  AND ({$billingModeSql}) IS DISTINCT FROM 'subscription_quota'";

        $bindings = [
            $from->format('Y-m-d H:i:s.uP'),
            $to->format('Y-m-d H:i:s.uP'),
        ];

        if ($budgetAccountId !== null) {
            $sql .= ' AND c.account_id = ?';
            $bindings[] = $budgetAccountId;
        }

        $sql .= ' GROUP BY p.currency';

        $rows = $db->select($sql, $bindings);

        return $this->rowsMixedAmountsToUsdMicros($rows);
    }

    /**
     * @param  array<array-key, mixed>  $rows
     * @return numeric-string
     */
    private function rowsAmountToUsdMicros(array $rows, string $field, bool $ceil = false): string
    {
        $usdToRubRate = $this->budgetPolicy->resolve($this->settings)['usd_to_rub_rate'];
        /** @var numeric-string $totalMicros */
        $totalMicros = '0';
        /** @var array<string, numeric-string> $unconvertible */
        $unconvertible = [];

        foreach ($rows as $row) {
            if (! is_object($row)) {
                continue;
            }
            $rowVars = get_object_vars($row);
            $raw = $rowVars[$field] ?? null;
            $amount = is_string($raw) || is_int($raw) || is_float($raw)
                ? FinancialAmount::normalize((string) $raw)
                : '0.00000000';

            if (bccomp($amount, '0', 8) === 0) {
                continue;
            }

            $currency = is_string($rowVars['currency'] ?? null) ? strtoupper(trim($rowVars['currency'])) : '';
            $micros = UsdCurrencyConverter::toUsdMicros($amount, $currency, $usdToRubRate, ceil: $ceil);
            if ($micros === null) {
                $key = $currency !== '' ? $currency : 'UNKNOWN';
                $unconvertible[$key] = bcadd($unconvertible[$key] ?? '0.00000000', $amount, 8);

                continue;
            }

            $totalMicros = bcadd($totalMicros, $micros, 0);
        }

        if ($unconvertible !== []) {
            throw new CurrencyConversionUnavailableException($unconvertible, $totalMicros);
        }

        return $totalMicros;
    }

    /**
     * Converts currency-grouped rows containing separate settled (HALF_EVEN) and reserved (CEIL) columns.
     *
     * @param  array<array-key, mixed>  $rows
     * @return numeric-string
     */
    private function rowsMixedAmountsToUsdMicros(array $rows): string
    {
        $usdToRubRate = $this->budgetPolicy->resolve($this->settings)['usd_to_rub_rate'];
        /** @var numeric-string $totalMicros */
        $totalMicros = '0';
        /** @var array<string, numeric-string> $unconvertible */
        $unconvertible = [];

        foreach ($rows as $row) {
            if (! is_object($row)) {
                continue;
            }
            $rowVars = get_object_vars($row);
            $currency = is_string($rowVars['currency'] ?? null) ? strtoupper(trim($rowVars['currency'])) : '';

            foreach (['settled_amount' => false, 'reserved_amount' => true] as $field => $ceil) {
                $raw = $rowVars[$field] ?? null;
                $amount = is_string($raw) || is_int($raw) || is_float($raw)
                    ? FinancialAmount::normalize((string) $raw)
                    : '0.00000000';

                if (bccomp($amount, '0', 8) === 0) {
                    continue;
                }

                $micros = UsdCurrencyConverter::toUsdMicros($amount, $currency, $usdToRubRate, ceil: $ceil);
                if ($micros === null) {
                    $key = $currency !== '' ? $currency : 'UNKNOWN';
                    $unconvertible[$key] = bcadd($unconvertible[$key] ?? '0.00000000', $amount, 8);

                    continue;
                }

                $totalMicros = bcadd($totalMicros, $micros, 0);
            }
        }

        if ($unconvertible !== []) {
            throw new CurrencyConversionUnavailableException($unconvertible, $totalMicros);
        }

        return $totalMicros;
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
     * @param  numeric-string  ...$values
     * @return numeric-string
     */
    private static function maxNumeric(string ...$values): string
    {
        $best = '0';
        foreach ($values as $value) {
            if (bccomp($value, $best, 0) > 0) {
                $best = $value;
            }
        }

        return $best;
    }

    private function db(): Connection
    {
        return DB::connection($this->options->connection);
    }
}
