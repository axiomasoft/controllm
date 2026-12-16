<?php

declare(strict_types=1);

namespace ControLlm\Application\Billing;

use ControLlm\Application\Metering\MeteringMath;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Contracts\Metering\IngestPort;
use ControLlm\Database\SchemaTables;
use ControLlm\Domain\Dto\Metering\NormalizedUsage;
use ControLlm\Errors\BudgetProblemException;
use Override;
use Packman\Attributes\Api;
use Packman\Config\Data\TablePrefix;
use PDO;
use PDOStatement;
use Ramsey\Uuid\Uuid;
use Throwable;

/**
 * Scoped PostgreSQL budget wallet ledger with exact carry_ticks floor arithmetic,
 * single-use DISPATCH fence, and canonical receipt fingerprints.
 *
 * @phpstan-type BudgetReceipt array{idempotency_key: string, state: string, debit_minor: string, debt_minor: string, currency: string, billing_period: string}
 */
#[Api(since: '1.3')]
final readonly class ScopedBudgetLedger implements IngestPort
{
    private const string NAMESPACE_ID = 'e40d2ee9-b4ca-52ab-95b3-7898494d70ce';

    private const string DENOMINATOR = '3000000';

    private string $walletsTable;

    private string $holdsTable;

    private string $receiptsTable;

    public function __construct(
        private PDO $db,
        private string $tenantRef,
        private string $productCode,
        private string $slotKey,
        ?TablePrefix $tablePrefix = null,
    ) {
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->walletsTable = $tablePrefix?->table('budget_wallets') ?? SchemaTables::table('budget_wallets');
        $this->holdsTable = $tablePrefix?->table('budget_holds') ?? SchemaTables::table('budget_holds');
        $this->receiptsTable = $tablePrefix?->table('budget_receipts') ?? SchemaTables::table('budget_receipts');
    }

    /** @return BudgetReceipt */
    public function reserve(string $reservationId, string $walletId, string $minor): array
    {
        return $this->apply($reservationId, 'RESERVE', $walletId, MeteringMath::positiveIntString($minor, 'minor'));
    }

    /** Floor the final fractional tick carry only after all outstanding holds have drained. */
    public function closePeriod(string $walletId): void
    {
        $sql = "UPDATE {$this->walletsTable} SET closed = true, carry_ticks = 0
            WHERE wallet_id = ? AND tenant_ref = ? AND product_code = ? AND slot_key = ? AND reserved_minor = 0 AND NOT closed";

        if ($this->run($sql, [$walletId, $this->tenantRef, $this->productCode, $this->slotKey])->rowCount() !== 1) {
            throw new BudgetProblemException('PERIOD_NOT_CLOSABLE', 409);
        }
    }

    /** Single-use dispatch fence ensuring a retry never invokes the provider twice. */
    public function dispatch(string $reservationId): void
    {
        $this->apply($reservationId, 'DISPATCH');
    }

    /** @return BudgetReceipt */
    public function expire(string $reservationId): array
    {
        return $this->apply($reservationId, 'EXPIRE');
    }

    /** @return BudgetReceipt */
    public function cancel(string $reservationId): array
    {
        return $this->apply($reservationId, 'CANCEL');
    }

    /**
     * Releases a hold only after reconciliation confirms no provider charge occurred.
     *
     * @return BudgetReceipt
     */
    public function release(string $reservationId): array
    {
        return $this->apply($reservationId, 'RELEASE');
    }

    /** @return BudgetReceipt */
    #[Override]
    public function settle(string $reservationId, NormalizedUsage $usage, bool $partial = false): array
    {
        if (! $usage->usageConfirmed || $usage->hasUnknownCounters()) {
            return $this->cancel($reservationId);
        }

        return $this->apply($reservationId, 'SETTLE', usage: $usage, partial: $partial);
    }

    /** @return BudgetReceipt */
    private function apply(
        string $reservationId,
        string $phase,
        ?string $walletId = null,
        ?string $minor = null,
        ?NormalizedUsage $usage = null,
        bool $partial = false,
    ): array {
        if (preg_match('/^ail_[0-7][0-9A-HJKMNP-TV-Z]{25}$/D', $reservationId) !== 1) {
            throw new BudgetProblemException('INVALID_RESERVATION_ID', 400);
        }

        $key = Uuid::uuid5(self::NAMESPACE_ID, substr($reservationId, 4).$phase)->toString();
        $fields = [
            $walletId,
            $minor,
            $usage?->provider,
            $usage?->model,
            $usage?->uncachedInputTokens,
            $usage?->outputTokens,
            $partial,
        ];
        CanonicalJson::assertNoFloats($fields);
        $digest = CanonicalJson::hash($fields, unescapedLineTerminators: true);

        $this->db->beginTransaction();

        try {
            $wallet = $this->row(
                "SELECT *, closed::int AS is_closed FROM {$this->walletsTable}
                 WHERE tenant_ref = ? AND product_code = ? AND slot_key = ?
                   AND wallet_id = COALESCE(?, (SELECT wallet_id FROM {$this->holdsTable} WHERE reservation_id = ?))
                 ORDER BY wallet_id ASC FOR UPDATE",
                [$this->tenantRef, $this->productCode, $this->slotKey, $walletId, $reservationId],
            );
            if ($wallet === []) {
                throw new BudgetProblemException('BUDGET_NOT_FOUND', 404);
            }

            $hold = $this->row(
                "SELECT * FROM {$this->holdsTable} WHERE reservation_id = ? AND wallet_id = ? FOR UPDATE",
                [$reservationId, $wallet['wallet_id']],
            );
            $prior = $this->row(
                "SELECT * FROM {$this->receiptsTable} WHERE idempotency_key = ?",
                [$key],
            );

            if ($prior !== []) {
                if ($hold === [] || $prior['fingerprint'] !== $digest || $phase === 'DISPATCH') {
                    throw new BudgetProblemException('IDEMPOTENCY_CONFLICT', 409);
                }
                $state = $prior['state'];
                $debit = $prior['debit_minor'];
                $debt = $prior['debt_minor'];
            } else {
                [$state, $debit, $debt] = $this->transition($reservationId, $phase, $wallet, $hold, $minor, $usage, $partial);
                $this->run(
                    "INSERT INTO {$this->receiptsTable}
                        (idempotency_key, reservation_id, phase, fingerprint, state, debit_minor, debt_minor)
                     VALUES (?, ?, ?, ?, ?, ?, ?)",
                    [$key, $reservationId, $phase, $digest, $state, $debit, $debt],
                );
            }

            $this->db->commit();

            return [
                'idempotency_key' => $key,
                'state' => $state,
                'debit_minor' => $debit,
                'debt_minor' => $debt,
                'currency' => $wallet['currency'],
                'billing_period' => $wallet['billing_period'],
            ];
        } catch (Throwable $exception) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $exception;
        }
    }

    /**
     * @param  array<string, string>  $wallet
     * @param  array<string, string>  $hold
     * @return array{0: string, 1: string, 2: string}
     */
    private function transition(
        string $reservationId,
        string $phase,
        array $wallet,
        array $hold,
        ?string $minor,
        ?NormalizedUsage $usage,
        bool $partial,
    ): array {
        $walletId = $wallet['wallet_id'];
        if ($phase === 'RESERVE' && $minor !== null) {
            if ($wallet['is_closed'] === '1') {
                throw new BudgetProblemException('PERIOD_CLOSED', 409);
            }
            $checkedMinor = MeteringMath::positiveIntString($minor, 'minor');
            if (bccomp($checkedMinor, (string) PHP_INT_MAX, 0) > 0
                || $this->run(
                    "UPDATE {$this->walletsTable}
                     SET reserved_minor = reserved_minor + ?
                     WHERE wallet_id = ? AND cap_minor - spent_minor - reserved_minor >= ?",
                    [$checkedMinor, $walletId, $checkedMinor],
                )->rowCount() !== 1) {
                throw new BudgetProblemException('CAP_EXCEEDED', 402);
            }
            if ($this->run(
                "INSERT INTO {$this->holdsTable} VALUES (?, ?, ?, 'HELD') ON CONFLICT DO NOTHING",
                [$reservationId, $walletId, $checkedMinor],
            )->rowCount() !== 1) {
                throw new BudgetProblemException('IDEMPOTENCY_CONFLICT', 409);
            }

            return ['HELD', '0', '0'];
        }

        $from = $hold['state'] ?? '';
        $state = match ($from.':'.$phase) {
            'HELD:EXPIRE' => 'EXPIRED',
            'HELD:DISPATCH' => 'DISPATCHING',
            'DISPATCHING:CANCEL' => 'PENDING_RECONCILIATION',
            'PENDING_RECONCILIATION:RELEASE' => 'RELEASED',
            'DISPATCHING:SETTLE' => $partial ? 'PARTIALLY_SETTLED' : 'SETTLED',
            'PENDING_RECONCILIATION:SETTLE' => $partial ? throw new BudgetProblemException('INVALID_TRANSITION', 409) : 'SETTLED',
            'EXPIRED:SETTLE' => 'debt-debit',
            default => throw new BudgetProblemException('INVALID_TRANSITION', 409),
        };

        if ($state !== 'debt-debit'
            && $this->run(
                "UPDATE {$this->holdsTable} SET state = ? WHERE reservation_id = ? AND state = ?",
                [$state, $reservationId, $from],
            )->rowCount() !== 1) {
            throw new BudgetProblemException('INVALID_TRANSITION', 409);
        }

        if ($state === 'DISPATCHING' || $state === 'PENDING_RECONCILIATION') {
            return [$state, '0', '0'];
        }

        $debit = '0';
        $debt = '0';
        $carry = MeteringMath::nonNegativeIntString($wallet['carry_ticks'], 'carry_ticks');
        $held = $state === 'debt-debit' ? '0' : MeteringMath::positiveIntString($hold['held_minor'], 'held_minor');

        if ($usage !== null) {
            $ticks = bcadd(
                bcmul((string) $usage->uncachedInputTokens, MeteringMath::nonNegativeIntString($wallet['input_ticks'], 'input_ticks'), 0),
                bcmul((string) $usage->outputTokens, MeteringMath::nonNegativeIntString($wallet['output_ticks'], 'output_ticks'), 0),
                0,
            );
            $total = bcadd($ticks, $carry, 0);
            $carry = bcmod($total, self::DENOMINATOR, 0);
            $amount = bcdiv($total, self::DENOMINATOR, 0);
            if (bccomp($amount, (string) PHP_INT_MAX, 0) > 0) {
                throw new BudgetProblemException('AMOUNT_OVERFLOW', 422);
            }
            $debit = bccomp($amount, $held, 0) > 0 ? $held : $amount;
            $debt = bcsub($amount, $debit, 0);
        }

        if ($wallet['is_closed'] === '1' && $state === 'debt-debit') {
            return [$state, $debit, $debt];
        }

        $this->run(
            "UPDATE {$this->walletsTable}
             SET reserved_minor = reserved_minor - ?, spent_minor = spent_minor + ?, carry_ticks = ?
             WHERE wallet_id = ?",
            [$held, $debit, $carry, $walletId],
        );

        return [$state, $debit, $debt];
    }

    /** @param list<string|null> $params */
    private function run(string $sql, array $params): PDOStatement
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return $stmt;
    }

    /**
     * @param  list<string|null>  $params
     * @return array<string, string>
     */
    private function row(string $sql, array $params): array
    {
        $row = $this->run($sql, $params)->fetch(PDO::FETCH_ASSOC);
        $result = [];
        if (is_array($row)) {
            foreach ($row as $name => $value) {
                if (is_string($value) || is_int($value)) {
                    $result[$name] = (string) $value;
                }
            }
        }

        return $result;
    }
}
