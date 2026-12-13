<?php

declare(strict_types=1);

namespace ControLlm\Infrastructure\Repositories\Catalog;

use Carbon\CarbonImmutable;
use ControLlm\Configuration\ControLlmOptions;
use ControLlm\Database\SchemaTables;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use OverflowException;
use Packman\Attributes\Api;

/**
 * Transactional repository for LLM provider account state, holds, and cooldown transitions.
 */
#[Api(since: '1.0')]
final readonly class LlmAccountRepository
{
    public function __construct(
        private ControLlmOptions $options = new ControLlmOptions,
    ) {}

    public function markAccountBalanceExhausted(string $accountId, string $reason): int
    {
        $connection = $this->options->connection;

        return $this->db()->transaction(static function () use ($connection, $accountId, $reason): int {
            $query = LlmAccount::on($connection);
            $query->getQuery()->lockForUpdate();
            /** @var LlmAccount|null $account */
            $account = $query->find($accountId);
            if ($account === null) {
                return 0;
            }

            self::applyBalanceHold($account, $reason, 'single_account', null);

            return 1;
        });
    }

    public function markBillingGroupBalanceExhausted(string $accountId, string $reason, ?string $billingGroupId = null): int
    {
        $connection = $this->options->connection;

        return $this->db()->transaction(static function () use ($connection, $accountId, $reason, $billingGroupId): int {
            $groupId = $billingGroupId !== null && $billingGroupId !== ''
                ? $billingGroupId
                : LlmAccount::on($connection)->whereKey($accountId)->value('billing_group_id');

            if (is_string($groupId) && $groupId !== '') {
                $groupQuery = LlmAccount::on($connection)->where('billing_group_id', $groupId);
                $groupQuery->getQuery()->orderBy('id')->lockForUpdate();
                /** @var Collection<int, LlmAccount> $accounts */
                $accounts = $groupQuery->get();

                if ($accounts->isEmpty()) {
                    return 0;
                }

                $count = 0;
                foreach ($accounts as $account) {
                    self::applyBalanceHold($account, $reason, 'billing_group', $groupId);
                    $count++;
                }

                return $count;
            }

            $singleQuery = LlmAccount::on($connection);
            $singleQuery->getQuery()->lockForUpdate();
            /** @var LlmAccount|null $account */
            $account = $singleQuery->find($accountId);
            if ($account === null) {
                return 0;
            }

            self::applyBalanceHold($account, $reason, 'single_account', null);

            return 1;
        });
    }

    public function markBalanceExhausted(string $accountId, string $reason, ?string $billingGroupId = null): int
    {
        return $this->markBillingGroupBalanceExhausted($accountId, $reason, $billingGroupId);
    }

    public function recordTopUp(string $accountId, int $amountMicros, string $actor, string $reason): void
    {
        if ($amountMicros <= 0) {
            throw new InvalidArgumentException('Top-up amount in microUSD must be positive.');
        }

        $connection = $this->options->connection;

        $this->db()->transaction(static function () use ($connection, $accountId, $amountMicros, $actor, $reason): void {
            $topUpQuery = LlmAccount::on($connection);
            $topUpQuery->getQuery()->lockForUpdate();
            /** @var LlmAccount $account */
            $account = $topUpQuery->findOrFail($accountId);
            if ($account->billing_mode === 'subscription_quota') {
                throw new InvalidArgumentException('USD top-ups are prohibited for subscription_quota accounts.');
            }
            LlmAccount::assertAllowedBillingTier($account->billing_tier);

            $previousDeposited = (string) ($account->credit_deposited_micros ?? 0);
            $newDeposited = bcadd($previousDeposited, (string) $amountMicros, 0);
            if (bccomp($newDeposited, (string) PHP_INT_MAX, 0) > 0) {
                throw new OverflowException('Deposited credit exceeds 64-bit integer microUSD range.');
            }
            $account->credit_deposited_micros = (int) $newDeposited;

            $syncConfig = is_array($account->billing_sync_config) ? $account->billing_sync_config : [];
            $holds = is_array($syncConfig['holds'] ?? null) ? $syncConfig['holds'] : [];
            $spendHold = is_array($holds['spend_hold'] ?? null) ? $holds['spend_hold'] : null;
            $hasActiveSpendHold = ($spendHold['active'] ?? false) === true;

            if (($account->estimatedRemainingMicros() ?? 0) > 0) {
                unset($holds['balance_hold'], $holds['group_balance_hold']);
                if ($holds === []) {
                    unset($syncConfig['holds']);
                } else {
                    $syncConfig['holds'] = $holds;
                }
                $account->billing_sync_config = $syncConfig === [] ? null : $syncConfig;
                $account->balance_exhausted_at = null;

                if ($account->status === 'balance_exhausted') {
                    if ($hasActiveSpendHold) {
                        $account->status = 'spend_limit_exceeded';
                        $account->status_reason = is_string($spendHold['reason'] ?? null) ? $spendHold['reason'] : 'spend_limit_exceeded';
                    } else {
                        $account->status = 'active';
                        $account->status_reason = sprintf('Top-up +%d microUSD by %s: %s', $amountMicros, $actor, $reason);
                    }
                }
            }

            if ($account->status === 'active' && $account->status_reason === null) {
                $account->status_reason = sprintf('Top-up +%d microUSD by %s: %s', $amountMicros, $actor, $reason);
            }
            $account->save();
        });
    }

    /**
     * @param  array<string, mixed>|null  $billingSyncConfig
     */
    public function updateProviderSpend(string $accountId, int $spentMicros, CarbonImmutable $syncedAt, ?array $billingSyncConfig = null): void
    {
        if ($spentMicros < 0) {
            throw new InvalidArgumentException('Provider-reported spend cannot be negative.');
        }

        $connection = $this->options->connection;

        $this->db()->transaction(static function () use ($connection, $accountId, $spentMicros, $syncedAt, $billingSyncConfig): void {
            $syncQuery = LlmAccount::on($connection);
            $syncQuery->getQuery()->lockForUpdate();
            /** @var LlmAccount $account */
            $account = $syncQuery->findOrFail($accountId);
            $account->provider_reported_spent_micros = $spentMicros;
            $account->provider_spend_synced_at = $syncedAt;
            if ($billingSyncConfig !== null) {
                $existingConfig = is_array($account->billing_sync_config) ? $account->billing_sync_config : [];
                if (isset($existingConfig['holds']) && ! isset($billingSyncConfig['holds'])) {
                    $billingSyncConfig['holds'] = $existingConfig['holds'];
                }
                if (isset($existingConfig['cooldowns']) && ! isset($billingSyncConfig['cooldowns'])) {
                    $billingSyncConfig['cooldowns'] = $existingConfig['cooldowns'];
                }
                $account->billing_sync_config = $billingSyncConfig;
            }
            $account->save();
        });
    }

    public function markSpendLimitExceeded(string $accountId, string $reason, ?string $billingGroupId = null): int
    {
        $connection = $this->options->connection;

        return $this->db()->transaction(static function () use ($connection, $accountId, $reason, $billingGroupId): int {
            $groupId = $billingGroupId !== null && $billingGroupId !== '' ? $billingGroupId : null;

            if ($groupId !== null) {
                $spendGroupQuery = LlmAccount::on($connection)->where('billing_group_id', $groupId);
                $spendGroupQuery->getQuery()->orderBy('id')->lockForUpdate();
                /** @var Collection<int, LlmAccount> $accounts */
                $accounts = $spendGroupQuery->get();

                $count = 0;
                foreach ($accounts as $account) {
                    if ($account->status === 'active') {
                        self::applySpendHold($account, $reason);
                        $count++;
                    }
                }

                return $count;
            }

            $spendQuery = LlmAccount::on($connection);
            $spendQuery->getQuery()->lockForUpdate();
            /** @var LlmAccount|null $account */
            $account = $spendQuery->find($accountId);
            if ($account === null) {
                return 0;
            }

            self::applySpendHold($account, $reason);

            return 1;
        });
    }

    public function markStatus(string $accountId, string $status, string $reason, ?CarbonImmutable $cooldownUntil = null): void
    {
        $connection = $this->options->connection;

        $this->db()->transaction(static function () use ($connection, $accountId, $status, $reason, $cooldownUntil): void {
            $statusQuery = LlmAccount::on($connection);
            $statusQuery->getQuery()->lockForUpdate();
            /** @var LlmAccount|null $account */
            $account = $statusQuery->find($accountId);
            if ($account === null) {
                return;
            }

            $account->status = $status;
            $account->status_reason = $reason;
            if ($cooldownUntil !== null) {
                $utcCooldown = $cooldownUntil->utc();
                $account->cooldown_until = $utcCooldown;
                $syncConfig = is_array($account->billing_sync_config) ? $account->billing_sync_config : [];
                $cooldowns = is_array($syncConfig['cooldowns'] ?? null) ? $syncConfig['cooldowns'] : [];
                $cooldowns['local_until'] = $utcCooldown->toIso8601String();
                $syncConfig['cooldowns'] = $cooldowns;
                $account->billing_sync_config = $syncConfig;
            }
            $account->save();
        });
    }

    public function applyTransientCooldown(string $accountId, string $reason, CarbonImmutable $cooldownUntil): void
    {
        $connection = $this->options->connection;

        $this->db()->transaction(static function () use ($connection, $accountId, $reason, $cooldownUntil): void {
            $cooldownQuery = LlmAccount::on($connection);
            $cooldownQuery->getQuery()->lockForUpdate();
            /** @var LlmAccount|null $account */
            $account = $cooldownQuery->find($accountId);
            if ($account === null) {
                return;
            }

            $utcCooldown = $cooldownUntil->utc();
            $syncConfig = is_array($account->billing_sync_config) ? $account->billing_sync_config : [];
            $cooldowns = is_array($syncConfig['cooldowns'] ?? null) ? $syncConfig['cooldowns'] : [];
            $existingLocal = is_string($cooldowns['local_until'] ?? null) && $cooldowns['local_until'] !== ''
                ? CarbonImmutable::parse($cooldowns['local_until'])->utc()
                : null;
            $nextLocal = ($existingLocal === null || $utcCooldown->gt($existingLocal))
                ? $utcCooldown
                : $existingLocal;
            $cooldowns['local_until'] = $nextLocal->toIso8601String();
            $syncConfig['cooldowns'] = $cooldowns;
            $account->billing_sync_config = $syncConfig;

            if ($account->cooldown_until === null || $utcCooldown->gt($account->cooldown_until)) {
                $account->cooldown_until = $utcCooldown;
            }

            if ($account->status === 'active') {
                $account->status_reason = $reason;
            }

            $account->save();
        });
    }

    public function reactivateExpiredQuotaExhausted(CarbonImmutable $now): int
    {
        $db = $this->db();

        $expiredQuery = LlmAccount::on($this->options->connection)
            ->where('status', 'quota_exhausted')
            ->where('locally_enabled', true);
        $expiredQuery->getQuery()->whereNotNull('cooldown_until');

        return $expiredQuery
            ->where('cooldown_until', '<=', $now->utc())
            ->update([
                'status' => 'active',
                'cooldown_until' => null,
                'billing_sync_config' => $db->raw("CASE WHEN billing_sync_config IS NOT NULL THEN NULLIF(billing_sync_config - 'cooldowns', '{}'::jsonb) ELSE NULL END"),
                'status_reason' => 'quota_reset_elapsed',
                'updated_at' => $db->raw('clock_timestamp()'),
            ]);
    }

    public function reactivateAccount(string $accountId, string $actor, string $reason): LlmAccount
    {
        $db = $this->db();
        $connection = $this->options->connection;
        $budgetAccountsTable = SchemaTables::table('budget_accounts', $db);

        return $db->transaction(static function () use ($db, $connection, $budgetAccountsTable, $accountId, $actor, $reason): LlmAccount {
            $cleanActor = trim($actor) !== '' ? trim($actor) : 'system:activate_llm_account';
            $cleanReason = trim($reason) !== '' ? trim($reason) : 'manual_activation';

            /** @var LlmAccount $targetMeta */
            $targetMeta = LlmAccount::on($connection)->findOrFail($accountId, ['id', 'budget_account_id']);
            $primaryBudgetAccountId = trim($targetMeta->budget_account_id);

            // Canonical lock order: create and lock budget_accounts BEFORE locking accounts (prevents AB-BA deadlock).
            if ($primaryBudgetAccountId !== '') {
                $db->insert(
                    "INSERT INTO {$budgetAccountsTable} (account_id, currency, unknown_count_threshold, policy_actor, policy_reason)
                     VALUES (?, 'USD', 1, ?, ?) ON CONFLICT DO NOTHING",
                    [$primaryBudgetAccountId, $cleanActor, $cleanReason],
                );
                $db->select(
                    "SELECT account_id, currency FROM {$budgetAccountsTable} WHERE account_id = ? ORDER BY account_id, currency FOR UPDATE",
                    [$primaryBudgetAccountId],
                );
            }

            $reactivateQuery = LlmAccount::on($connection);
            $reactivateQuery->getQuery()->lockForUpdate();
            /** @var LlmAccount $account */
            $account = $reactivateQuery->findOrFail($accountId);

            // Re-check budget_account_id after acquiring accounts lock in case it changed concurrently.
            $lockedBudgetAccountId = trim($account->budget_account_id);
            if ($lockedBudgetAccountId !== '' && $lockedBudgetAccountId !== $primaryBudgetAccountId) {
                $db->insert(
                    "INSERT INTO {$budgetAccountsTable} (account_id, currency, unknown_count_threshold, policy_actor, policy_reason)
                     VALUES (?, 'USD', 1, ?, ?) ON CONFLICT DO NOTHING",
                    [$lockedBudgetAccountId, $cleanActor, $cleanReason],
                );
                $db->select(
                    "SELECT account_id, currency FROM {$budgetAccountsTable} WHERE account_id = ? ORDER BY account_id, currency FOR UPDATE",
                    [$lockedBudgetAccountId],
                );
            }

            LlmAccount::assertAllowedBillingTier($account->billing_tier);

            $syncConfig = is_array($account->billing_sync_config) ? $account->billing_sync_config : [];
            $holds = is_array($syncConfig['holds'] ?? null) ? $syncConfig['holds'] : [];
            unset($holds['balance_hold'], $holds['group_balance_hold'], $holds['spend_hold']);
            if ($holds === []) {
                unset($syncConfig['holds']);
            } else {
                $syncConfig['holds'] = $holds;
            }
            unset($syncConfig['cooldowns']);

            $account->billing_sync_config = $syncConfig === [] ? null : $syncConfig;
            $account->balance_exhausted_at = null;
            $account->cooldown_until = null;
            $account->locally_enabled = true;
            $account->status = 'active';
            $account->status_reason = sprintf('Activated by %s: %s', $cleanActor, $cleanReason);
            $account->save();

            return $account;
        });
    }

    private static function applyBalanceHold(LlmAccount $account, string $reason, string $scope, ?string $billingGroupId): void
    {
        $syncConfig = is_array($account->billing_sync_config) ? $account->billing_sync_config : [];
        $holds = is_array($syncConfig['holds'] ?? null) ? $syncConfig['holds'] : [];

        if ($account->status === 'spend_limit_exceeded' && ! isset($holds['spend_hold'])) {
            $holds['spend_hold'] = [
                'active' => true,
                'reason' => $account->status_reason ?? 'spend_limit_exceeded',
            ];
        }

        $existingBalanceHold = is_array($holds['balance_hold'] ?? null) ? $holds['balance_hold'] : null;
        $hasExistingSingleAccountHold = $account->status === 'balance_exhausted'
            && is_array($existingBalanceHold)
            && ($existingBalanceHold['active'] ?? false) === true
            && ($existingBalanceHold['scope'] ?? null) === 'single_account';

        if ($scope === 'billing_group' && $hasExistingSingleAccountHold) {
            $holds['group_balance_hold'] = [
                'active' => true,
                'billing_group_id' => $billingGroupId,
                'reason' => $reason,
            ];
        } else {
            $holds['balance_hold'] = [
                'active' => true,
                'scope' => $scope,
                'billing_group_id' => $billingGroupId,
                'reason' => $reason,
            ];
        }
        $syncConfig['holds'] = $holds;

        $account->billing_sync_config = $syncConfig;
        $account->balance_exhausted_at = CarbonImmutable::now('UTC');

        if ($account->status !== 'spend_limit_exceeded') {
            $account->status = 'balance_exhausted';
            $account->status_reason = $reason;
        }

        $account->save();
    }

    private static function applySpendHold(LlmAccount $account, string $reason): void
    {
        $syncConfig = is_array($account->billing_sync_config) ? $account->billing_sync_config : [];
        $holds = is_array($syncConfig['holds'] ?? null) ? $syncConfig['holds'] : [];
        $holds['spend_hold'] = [
            'active' => true,
            'reason' => $reason,
        ];
        $syncConfig['holds'] = $holds;
        $account->billing_sync_config = $syncConfig;

        if ($account->status !== 'balance_exhausted') {
            $account->status = 'spend_limit_exceeded';
            $account->status_reason = $reason;
        }

        $account->save();
    }

    private function db(): Connection
    {
        return DB::connection($this->options->connection);
    }
}
