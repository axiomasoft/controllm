<?php

declare(strict_types=1);

namespace ControLlm\Application\Billing;

use Carbon\CarbonImmutable;
use ControLlm\Configuration\ControLlmOptions;
use ControLlm\Database\SchemaTables;
use ControLlm\Domain\Dto\Requests\CostMath;
use ControLlm\Domain\Dto\Requests\FinancialAmount;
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
        if ($account->credit_deposited_micros === null) {
            return null;
        }

        $db = $this->db();
        $periodsTable = SchemaTables::table('budget_periods', $db);
        $callsTable = SchemaTables::table('provider_calls', $db);
        $reservationsTable = SchemaTables::table('budget_reservations', $db);

        $deposited = (string) $account->credit_deposited_micros;
        $ledgerSpent = (string) $account->ledger_spent_micros;
        $reportedSpent = (string) ($account->provider_reported_spent_micros ?? 0);
        $ledgerReserved = (string) $account->ledger_reserved_micros;

        $periodRow = $db->selectOne(
            "SELECT COALESCE(SUM(spent), 0)::numeric(24,8) AS spent, COALESCE(SUM(reserved), 0)::numeric(24,8) AS reserved
             FROM {$periodsTable} WHERE account_id = ?",
            [$account->budget_account_id],
        );

        $periodSpent = $this->rowAmountMicros($periodRow, 'spent');
        $periodReserved = $this->rowAmountMicros($periodRow, 'reserved');

        $openReservedRow = $db->selectOne(
            "SELECT COALESCE(SUM(r.upper_bound), 0)::numeric(24,8) AS amount
             FROM {$callsTable} c
             JOIN {$reservationsTable} r ON r.id = c.reservation_id
             WHERE c.account_id = ?
               AND r.state = 'reserved'
               AND c.outcome IS DISTINCT FROM 'not_sent'",
            [$account->budget_account_id],
        );
        $openReserved = $this->rowAmountMicros($openReservedRow, 'amount');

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

        $rows = $db->select(<<<SQL
            SELECT p.account_id, p.currency, COALESCE(SUM(r.upper_bound), 0)::numeric(24,8) AS amount
            FROM {$requestsTable} q
            JOIN {$callsTable} c ON c.logical_request_id = q.logical_request_id
            JOIN {$reservationsTable} r ON r.id = c.reservation_id
            JOIN {$periodsTable} p ON p.id = r.period_id
            WHERE r.state = 'reserved'
              AND q.state IN ('unknown', 'abandoned_unknown')
            GROUP BY p.account_id, p.currency
            ORDER BY p.account_id, p.currency
        SQL);

        $result = [];
        foreach ($rows as $row) {
            if (! is_object($row) || ! is_string($row->account_id ?? null) || ! is_string($row->currency ?? null)) {
                continue;
            }
            $usd = isset($row->amount) && is_string($row->amount)
                ? FinancialAmount::normalize($row->amount)
                : '0.00000000';

            $result[] = [
                'account_id' => $row->account_id,
                'currency' => $row->currency,
                'amount_micros' => (string) CostMath::usdStringToMicros($usd),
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
        $normalized = FinancialAmount::normalize($amount);
        if ($currency === 'USD') {
            return $normalized;
        }
        if ($currency === 'RUB' && is_finite($usdToRubRate) && $usdToRubRate > 0.0) {
            $encoded = json_encode($usdToRubRate, JSON_PRESERVE_ZERO_FRACTION);
            $rateStr = is_string($encoded) ? FinancialAmount::normalize($encoded) : '0.00000000';
            if (bccomp($rateStr, '0', 8) > 0) {
                return FinancialAmount::normalize(bcdiv($normalized, $rateStr, 8));
            }
        }

        return null;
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
        $reservationsTable = SchemaTables::table('budget_reservations', $db);

        $row = $db->selectOne(<<<SQL
            SELECT COALESCE(SUM(
                COALESCE(c.cost_actual, CASE WHEN r.state = 'reserved' THEN r.upper_bound ELSE COALESCE(r.settled_amount, 0) END)
            ), 0)::numeric(24,8) AS amount
            FROM {$callScopesTable} s
            JOIN {$callsTable} c ON c.physical_call_id = s.physical_call_id
            JOIN {$reservationsTable} r ON r.id = c.reservation_id
            WHERE s.spend_scope_key = ?
              AND c.outcome IS DISTINCT FROM 'not_sent'
        SQL, [$spendScopeKey]);

        return $this->rowAmountMicros($row, 'amount');
    }

    /**
     * @return numeric-string
     */
    private function sumSentOrClaimedMicros(string $budgetAccountId, CarbonImmutable $from, CarbonImmutable $to, bool $inclusiveStart): string
    {
        $db = $this->db();
        $callsTable = SchemaTables::table('provider_calls', $db);
        $reservationsTable = SchemaTables::table('budget_reservations', $db);
        $startOp = $inclusiveStart ? '>=' : '>';

        $row = $db->selectOne(<<<SQL
            SELECT COALESCE(SUM(
                COALESCE(c.cost_actual, CASE WHEN r.state = 'reserved' THEN r.upper_bound ELSE COALESCE(r.settled_amount, 0) END)
            ), 0)::numeric(24,8) AS amount
            FROM {$callsTable} c
            JOIN {$reservationsTable} r ON r.id = c.reservation_id
            WHERE c.account_id = ?
              AND COALESCE(c.sent_at, c.send_claimed_at) {$startOp} ?::timestamptz
              AND COALESCE(c.sent_at, c.send_claimed_at) <= ?::timestamptz
              AND c.outcome IS DISTINCT FROM 'not_sent'
        SQL, [
            $budgetAccountId,
            $from->format('Y-m-d H:i:s.uP'),
            $to->format('Y-m-d H:i:s.uP'),
        ]);

        return $this->rowAmountMicros($row, 'amount');
    }

    /**
     * @return numeric-string
     */
    private function sumUnsentReservedMicros(string $budgetAccountId): string
    {
        $db = $this->db();
        $callsTable = SchemaTables::table('provider_calls', $db);
        $reservationsTable = SchemaTables::table('budget_reservations', $db);

        $row = $db->selectOne(<<<SQL
            SELECT COALESCE(SUM(r.upper_bound), 0)::numeric(24,8) AS amount
            FROM {$callsTable} c
            JOIN {$reservationsTable} r ON r.id = c.reservation_id
            WHERE c.account_id = ?
              AND COALESCE(c.sent_at, c.send_claimed_at) IS NULL
              AND r.state = 'reserved'
              AND c.outcome IS DISTINCT FROM 'not_sent'
        SQL, [$budgetAccountId]);

        return $this->rowAmountMicros($row, 'amount');
    }

    /**
     * @return numeric-string
     */
    private function sumCallsMicros(?string $budgetAccountId, CarbonImmutable $from, CarbonImmutable $to, bool $settledOnly = false): string
    {
        $db = $this->db();
        $callsTable = SchemaTables::table('provider_calls', $db);
        $reservationsTable = SchemaTables::table('budget_reservations', $db);

        $amountExpr = $settledOnly
            ? 'COALESCE(c.cost_actual, r.settled_amount, 0)'
            : "COALESCE(c.cost_actual, CASE WHEN r.state = 'reserved' THEN r.upper_bound ELSE COALESCE(r.settled_amount, 0) END)";

        $timeClause = $settledOnly
            ? 'COALESCE(c.sent_at, c.send_claimed_at) >= ?::timestamptz
               AND COALESCE(c.sent_at, c.send_claimed_at) <= ?::timestamptz
               AND r.state = \'settled\''
            : '((COALESCE(c.sent_at, c.send_claimed_at) >= ?::timestamptz
                 AND COALESCE(c.sent_at, c.send_claimed_at) <= ?::timestamptz)
                OR (COALESCE(c.sent_at, c.send_claimed_at) IS NULL AND r.state = \'reserved\'))';

        $sql = "SELECT COALESCE(SUM({$amountExpr}), 0)::numeric(24,8) AS amount
                FROM {$callsTable} c
                JOIN {$reservationsTable} r ON r.id = c.reservation_id
                WHERE {$timeClause}
                  AND c.outcome IS DISTINCT FROM 'not_sent'";

        $bindings = [
            $from->format('Y-m-d H:i:s.uP'),
            $to->format('Y-m-d H:i:s.uP'),
        ];

        if ($budgetAccountId !== null) {
            $sql .= ' AND c.account_id = ?';
            $bindings[] = $budgetAccountId;
        }

        $row = $db->selectOne($sql, $bindings);

        return $this->rowAmountMicros($row, 'amount');
    }

    /**
     * @return numeric-string
     */
    private function rowAmountMicros(mixed $row, string $field): string
    {
        $rowVars = is_object($row) ? get_object_vars($row) : [];
        $raw = $rowVars[$field] ?? null;
        $usd = is_string($raw) || is_int($raw) || is_float($raw)
            ? FinancialAmount::normalize((string) $raw)
            : '0.00000000';

        return (string) CostMath::usdStringToMicros($usd);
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
