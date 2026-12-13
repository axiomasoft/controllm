<?php

declare(strict_types=1);

namespace ControLlm\Infrastructure\Repositories\Catalog;

use Carbon\CarbonImmutable;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Configuration\ControLlmOptions;
use ControLlm\Database\SchemaTables;
use ControLlm\Domain\Dto\Requests\CostMath;
use ControLlm\Domain\Dto\Requests\FinancialAmount;
use ControLlm\Infrastructure\Database\DatabaseClock;
use ControLlm\Infrastructure\Database\SqlRow;
use ControLlm\Infrastructure\Eloquent\ExecutionTarget;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use ControLlm\Infrastructure\Eloquent\LlmModel;
use ControLlm\Infrastructure\Eloquent\Provider;
use DateTimeImmutable;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Packman\Attributes\Api;
use UnexpectedValueException;

/**
 * Repository for direct and external gateway execution targets, quota snapshots, and atomic account upserts.
 *
 * @phpstan-type QuotaWindow array{
 *     window_seconds: int,
 *     used_ratio?: int|float|null,
 *     remaining_ratio?: int|float|null,
 *     resets_at?: ?string,
 *     window_state: string
 * }
 * @phpstan-type QuotaSummary array{
 *     window_5h?: QuotaWindow|null,
 *     window_7d?: QuotaWindow|null,
 *     extra_windows?: list<QuotaWindow>,
 *     daily_budget_used_usd?: ?string,
 *     daily_budget_limit_usd?: ?string,
 *     active_inflight: int,
 *     max_concurrency: int,
 *     probed_at?: ?string
 * }
 * @phpstan-type CatalogTarget array{
 *     account_id: string, model_id: string, kind: string, provider: string, label: string, display_name: string,
 *     allowed_efforts: list<string>, default_effort: ?string, capabilities: array<string, mixed>,
 *     pricing?: array<string, mixed>|null, quota_group: string, billing_mode: string, billing_tier?: ?string,
 *     availability: string, cooldown_until: ?string, quota_summary?: QuotaSummary|null
 * }
 */
#[Api(since: '1.0')]
final readonly class ExecutionTargetRepository
{
    private const array SYNCABLE_ACCOUNT_STATUSES = ['active', 'auth_expired', 'disabled'];

    public function __construct(
        private ControLlmOptions $options = new ControLlmOptions,
    ) {}

    public function selectable(string $id): ExecutionTarget
    {
        $query = ExecutionTarget::on($this->options->connection)->with(['account', 'model']);
        (new ExecutionTarget)->scopeRemoteSelectable($query);
        $query->getQuery()->lockForUpdate();

        return $query->whereKey($id)->first()
            ?? throw new InvalidArgumentException('Execution target is unavailable for new runs.');
    }

    /**
     * Gives every direct API account a route to each active model of its provider.
     *
     * @return int number of targets created
     */
    public function provisionDirectApi(?string $accountId = null, ?int $modelId = null): int
    {
        $db = $this->db();
        $accountsTable = SchemaTables::table('accounts', $db);
        $providersTable = SchemaTables::table('providers', $db);
        $modelsTable = SchemaTables::table('models', $db);
        $targetsTable = SchemaTables::table('execution_targets', $db);

        $pairs = SqlRow::all(<<<SQL
            SELECT a.id AS account_id, m.id AS model_id, m.model_key, m.sort_order, p.code AS provider_code
            FROM {$accountsTable} a
            JOIN {$providersTable} p ON p.id = a.provider_id
            JOIN {$modelsTable} m ON m.vendor = p.code
            WHERE a.execution_via = 'direct_api'
              AND p.transport_kind = 'direct_api'
              AND m.is_active
              AND (CAST(? AS uuid) IS NULL OR a.id = CAST(? AS uuid))
              AND (CAST(? AS bigint) IS NULL OR m.id = CAST(? AS bigint))
              AND NOT EXISTS (SELECT 1 FROM {$targetsTable} t WHERE t.account_id = a.id AND t.model_id = m.id)
            ORDER BY a.id, m.id
        SQL, [$accountId, $accountId, $modelId, $modelId], $db);

        $rows = [];
        foreach ($pairs as $pair) {
            $modelKey = $pair->string('model_key');
            if (LlmModel::isBannedModelKey($modelKey)) {
                continue;
            }
            $rows[] = [
                'id' => (string) Str::uuid7(),
                'account_id' => $pair->string('account_id'),
                'model_id' => $pair->int('model_id'),
                'remote_model_id' => $modelKey,
                'quota_group' => $pair->string('provider_code'),
                'priority' => $pair->int('sort_order'),
            ];
        }

        return $rows === [] ? 0 : $db->table($targetsTable)->insertOrIgnore($rows);
    }

    /**
     * @param  list<CatalogTarget>  $targets
     * @param  (callable(array<string, mixed>): void)|null  $meteredPricingValidator
     */
    public function sync(
        string $connection,
        int $revision,
        string $observedAt,
        array $targets,
        ?string $budgetAccount = null,
        string $providerCode = 'external',
        string $watermarkKey = 'remote_catalog',
        string $cliExecutionVia = 'remote_cli',
        string $apiExecutionVia = 'remote_api',
        ?callable $meteredPricingValidator = null,
    ): void {
        $db = $this->db();
        $connName = $this->options->connection;
        $targetsTable = SchemaTables::table('execution_targets', $db);
        $accountsTable = SchemaTables::table('accounts', $db);
        $quotaTable = SchemaTables::table('account_quota_snapshots', $db);

        $resolvedBudget = $budgetAccount !== null && trim($budgetAccount) !== ''
            ? trim($budgetAccount)
            : $providerCode.'-default';

        $db->transaction(function () use (
            $db,
            $connName,
            $targetsTable,
            $accountsTable,
            $quotaTable,
            $connection,
            $revision,
            $observedAt,
            $targets,
            $resolvedBudget,
            $providerCode,
            $watermarkKey,
            $cliExecutionVia,
            $apiExecutionVia,
            $meteredPricingValidator,
        ): void {
            $providerQuery = Provider::on($connName)->where('code', $providerCode)->where('is_active', true);
            $providerQuery->getQuery()->lockForUpdate();
            $provider = $providerQuery->sole();
            $options = $provider->connection_config ?? collect();
            $watermarks = $options->get($watermarkKey, []);
            if (! is_array($watermarks)) {
                throw new UnexpectedValueException('Invalid external catalog watermarks.');
            }
            $previous = $watermarks[$connection] ?? null;
            if ($previous !== null) {
                if (! is_array($previous) || ! is_int($previous['revision'] ?? null) || ! is_string($previous['observed_at'] ?? null)) {
                    throw new UnexpectedValueException('Invalid external catalog watermark for '.$connection.'.');
                }
                if ($previous['revision'] > $revision
                    || ($previous['revision'] === $revision && new DateTimeImmutable($previous['observed_at']) > new DateTimeImmutable($observedAt))) {
                    return;
                }
            }

            $now = DatabaseClock::now($db)->utc();
            $accountIdsForConnection = LlmAccount::on($connName)
                ->where('provider_id', $provider->id)
                ->where('remote_connection_id', $connection)
                ->pluck('id');

            /** @var array<string, ?CarbonImmutable> $existingTargetCooldowns */
            $existingTargetCooldowns = [];
            /** @var array<string, ?CarbonImmutable> $existingQuotaCooldowns */
            $existingQuotaCooldowns = [];

            if ($accountIdsForConnection->isNotEmpty()) {
                $existingTargetRows = $db->table($targetsTable)
                    ->whereIn('account_id', $accountIdsForConnection->all())
                    ->whereNotNull('cooldown_until')
                    ->get(['account_id', 'model_id', 'cooldown_until']);
                foreach ($existingTargetRows as $existingRow) {
                    if (is_string($existingRow->account_id ?? null)
                        && is_numeric($existingRow->model_id ?? null)
                        && is_string($existingRow->cooldown_until ?? null)) {
                        $existingTargetCooldowns[$existingRow->account_id.'|'.(int) $existingRow->model_id] = CarbonImmutable::parse($existingRow->cooldown_until)->utc();
                    }
                }

                $existingQuotaRows = $db->table($quotaTable)
                    ->whereIn('account_id', $accountIdsForConnection->all())
                    ->whereNotNull('cooldown_until')
                    ->get(['account_id', 'quota_group', 'cooldown_until']);
                foreach ($existingQuotaRows as $existingRow) {
                    if (is_string($existingRow->account_id ?? null)
                        && is_string($existingRow->quota_group ?? null)
                        && is_string($existingRow->cooldown_until ?? null)) {
                        $existingQuotaCooldowns[$existingRow->account_id.'|'.$existingRow->quota_group] = CarbonImmutable::parse($existingRow->cooldown_until)->utc();
                    }
                }

                $db->table($targetsTable)
                    ->whereIn('account_id', $accountIdsForConnection->all())
                    ->update([
                        'is_available_remote' => false,
                        'catalog_revision' => $revision,
                        'synced_at' => $observedAt,
                        'updated_at' => $db->raw('clock_timestamp()'),
                    ]);

                $db->table($accountsTable)
                    ->whereIn('id', $accountIdsForConnection->all())
                    ->update([
                        'is_available_remote' => false,
                        'last_synced_at' => $observedAt,
                        'updated_at' => $db->raw('clock_timestamp()'),
                    ]);
            }

            $accountSummaries = $this->summarizeAccounts($targets);

            /** @var array<string, LlmAccount> $syncedAccounts */
            $syncedAccounts = [];
            /** @var array<string, array<string, mixed>> $targetRows */
            $targetRows = [];
            /** @var array<string, array{account_id: string, model_id: int}> $quarantinedPairs */
            $quarantinedPairs = [];
            /** @var array<string, array<string, mixed>> $quotaRows */
            $quotaRows = [];

            foreach ($targets as $target) {
                LlmModel::assertAllowedModelKey($target['model_id']);
                if (($target['capabilities']['allows_free_tier_commercial'] ?? false) === true) {
                    throw new InvalidArgumentException('Commercial Free Tier target is prohibited.');
                }

                $normalizedPricing = self::normalizePricing($target['pricing'] ?? null);
                $remoteAccountId = $target['account_id'];
                $account = $syncedAccounts[$remoteAccountId] ??= $this->upsertAccount(
                    $provider,
                    $connection,
                    $resolvedBudget,
                    $observedAt,
                    $target,
                    $accountSummaries[$remoteAccountId],
                    $cliExecutionVia,
                    $apiExecutionVia,
                );
                $model = $this->resolveOrCreateModel($target, $normalizedPricing);
                $hasValidPricing = self::hasValidTargetLaunchPricing(
                    $target['billing_mode'],
                    $normalizedPricing ?? $model->pricing,
                    $meteredPricingValidator,
                );
                $targetLocallyEnabled = $account->locally_enabled && $model->is_active && $hasValidPricing;
                $pairKey = $account->id.'|'.$model->id;
                if (! $targetLocallyEnabled) {
                    $quarantinedPairs[$pairKey] = ['account_id' => $account->id, 'model_id' => $model->id];
                } else {
                    unset($quarantinedPairs[$pairKey]);
                }

                $mergedTargetCooldown = self::mergeFutureCooldown(
                    $existingTargetCooldowns[$pairKey] ?? null,
                    $target['cooldown_until'],
                    $now,
                );

                $targetRows[$pairKey] = [
                    'id' => (string) Str::uuid7(),
                    'account_id' => $account->id,
                    'model_id' => $model->id,
                    'remote_model_id' => $target['model_id'],
                    'quota_group' => $target['quota_group'],
                    'allowed_efforts' => CanonicalJson::encode($target['allowed_efforts']),
                    'default_effort' => $target['default_effort'],
                    'context_window_override' => self::resolveContextWindowOverride($target['provider'], $target['model_id']),
                    'capabilities_override' => CanonicalJson::encode((object) $target['capabilities']),
                    'pricing_override' => $normalizedPricing !== null ? CanonicalJson::encode((object) $normalizedPricing) : null,
                    'availability' => $target['availability'],
                    'cooldown_until' => $mergedTargetCooldown,
                    'priority' => $target['kind'] === 'cli' ? 10 : 60,
                    'catalog_revision' => $revision,
                    'synced_at' => $observedAt,
                    'is_available_remote' => ! in_array($target['availability'], ExecutionTarget::UNAVAILABLE_FOR_NEW_RUNS, true),
                    'locally_enabled' => $targetLocallyEnabled,
                    'updated_at' => $db->raw('clock_timestamp()'),
                ];

                $quotaSummary = $target['quota_summary'] ?? null;
                if (is_array($quotaSummary)) {
                    $quotaKey = $account->id.'|'.$target['quota_group'];
                    $quotaRows[$quotaKey] = $this->buildQuotaSnapshotRow(
                        $account->id,
                        $target['quota_group'],
                        $quotaSummary,
                        self::mergeFutureCooldown($existingQuotaCooldowns[$quotaKey] ?? null, $target['cooldown_until'], $now),
                        $observedAt,
                    );
                }
            }

            $targetUpdate = [
                'remote_model_id',
                'quota_group',
                'allowed_efforts',
                'default_effort',
                'context_window_override',
                'capabilities_override',
                'pricing_override',
                'availability',
                'cooldown_until',
                'priority',
                'catalog_revision',
                'synced_at',
                'is_available_remote',
                'updated_at',
            ];

            foreach (array_chunk(array_values($targetRows), 500) as $batch) {
                $db->table($targetsTable)->upsert($batch, ['account_id', 'model_id'], $targetUpdate);
            }
            foreach ($quarantinedPairs as $pair) {
                $db->table($targetsTable)
                    ->where('account_id', $pair['account_id'])
                    ->where('model_id', $pair['model_id'])
                    ->update([
                        'locally_enabled' => false,
                        'updated_at' => $db->raw('clock_timestamp()'),
                    ]);
            }

            $quotaUpdate = [
                'window_5h_state',
                'window_5h_used_fraction',
                'window_5h_resets_at',
                'window_7d_state',
                'window_7d_used_fraction',
                'window_7d_resets_at',
                'extra_windows',
                'daily_budget_used_micros',
                'daily_budget_limit_micros',
                'cooldown_until',
                'probed_at',
                'synced_at',
            ];

            foreach (array_chunk(array_values($quotaRows), 500) as $batch) {
                $db->table($quotaTable)->upsert($batch, ['account_id', 'quota_group'], $quotaUpdate);
            }

            $watermarks[$connection] = ['revision' => $revision, 'observed_at' => $observedAt];
            $provider->connection_config = $options->put($watermarkKey, $watermarks);
            $provider->save();
        });
    }

    /**
     * Atomically upserts an account and guarantees a fail-closed `{$p}budget_accounts` row exists.
     *
     * @param  CatalogTarget  $target
     * @param  array{status: string, cooldown_until: ?string, active_inflight: ?int, max_concurrency: ?int}  $summary
     */
    public function upsertAccount(
        Provider $provider,
        string $connection,
        string $budgetAccount,
        string $observedAt,
        array $target,
        array $summary,
        string $cliExecutionVia = 'remote_cli',
        string $apiExecutionVia = 'remote_api',
    ): LlmAccount {
        $db = $this->db();
        $budgetAccountsTable = SchemaTables::table('budget_accounts', $db);
        $connName = $this->options->connection;

        if (trim($budgetAccount) !== '') {
            $db->statement(
                "INSERT INTO {$budgetAccountsTable} (account_id, currency, unknown_count_threshold, policy_actor, policy_reason)
                 VALUES (?, ?, ?, ?, ?)
                 ON CONFLICT (account_id) DO NOTHING",
                [trim($budgetAccount), 'USD', 1, 'system:catalog_sync', 'external_catalog_sync'],
            );
        }

        $executionVia = $target['kind'] === 'cli' ? $cliExecutionVia : $apiExecutionVia;
        $rawTier = $target['billing_tier'] ?? null;
        if (is_string($rawTier) && $rawTier !== '') {
            LlmAccount::assertAllowedBillingTier($rawTier);
        }

        /** @var LlmAccount|null $existing */
        $existing = LlmAccount::on($connName)
            ->where('remote_connection_id', $connection)
            ->where('remote_account_id', $target['account_id'])
            ->first();

        if ($existing !== null) {
            $now = DatabaseClock::now($db)->utc();
            [$effectiveCooldown, $updatedSyncConfig] = self::recomputeAccountCooldown(
                existing: $existing,
                remoteCooldown: $summary['cooldown_until'],
                now: $now,
            );
            $attributes = [
                'provider_id' => $provider->id,
                'execution_via' => $executionVia,
                'remote_provider' => $target['provider'],
                'billing_mode' => $target['billing_mode'],
                'cooldown_until' => $effectiveCooldown,
                'billing_sync_config' => $updatedSyncConfig,
                'is_available_remote' => true,
                'last_synced_at' => $observedAt,
            ];
            if (in_array($existing->status, self::SYNCABLE_ACCOUNT_STATUSES, true)) {
                $attributes['status'] = $summary['status'];
            }
            if ($summary['active_inflight'] !== null) {
                $attributes['active_inflight'] = $summary['active_inflight'];
            }
            if ($summary['max_concurrency'] !== null) {
                $attributes['max_concurrency'] = $summary['max_concurrency'];
            }
            if ($existing->billing_mode !== $target['billing_mode']) {
                if (is_string($rawTier) && self::isVerifiedTierForMode($target['billing_mode'], $rawTier)) {
                    $attributes['billing_tier'] = $rawTier;
                } else {
                    $attributes['billing_tier'] = 'unknown_unverified';
                    $attributes['locally_enabled'] = false;
                }
            } elseif ($existing->billing_tier === 'unknown_unverified' && is_string($rawTier) && self::isVerifiedTierForMode($target['billing_mode'], $rawTier)) {
                $attributes['billing_tier'] = $rawTier;
            } elseif (
                $rawTier === 'unknown_unverified'
                || (is_string($rawTier) && $rawTier !== '' && ! self::isVerifiedTierForMode($target['billing_mode'], $rawTier))
                || ! self::isVerifiedTierForMode($target['billing_mode'], $existing->billing_tier)
            ) {
                $attributes['billing_tier'] = 'unknown_unverified';
                $attributes['locally_enabled'] = false;
            }
            $existing->forceFill($attributes)->save();

            return $existing;
        }

        $label = $target['label'];
        if (LlmAccount::on($connName)->where('label', $label)->getQuery()->exists()) {
            $label = $connection.':'.$label.':'.substr($target['account_id'], 0, 8);
        }

        if (is_string($rawTier) && self::isVerifiedTierForMode($target['billing_mode'], $rawTier)) {
            $billingTier = $rawTier;
            $locallyEnabled = true;
        } else {
            $billingTier = 'unknown_unverified';
            $locallyEnabled = false;
        }

        $initialRemoteCooldown = $summary['cooldown_until'] !== null && trim($summary['cooldown_until']) !== ''
            ? CarbonImmutable::parse($summary['cooldown_until'])->utc()->toIso8601String()
            : null;
        $initialSyncConfig = $initialRemoteCooldown !== null
            ? ['cooldowns' => ['local_until' => null, 'remote_until' => $initialRemoteCooldown]]
            : null;

        /** @var LlmAccount $created */
        $created = LlmAccount::on($connName)->create([
            'id' => (string) Str::uuid7(),
            'provider_id' => $provider->id,
            'execution_via' => $executionVia,
            'remote_connection_id' => $connection,
            'remote_account_id' => $target['account_id'],
            'remote_provider' => $target['provider'],
            'label' => $label,
            'credential_key' => null,
            'budget_account_id' => $budgetAccount,
            'billing_mode' => $target['billing_mode'],
            'billing_tier' => $billingTier,
            'status' => $summary['status'],
            'cooldown_until' => $initialRemoteCooldown,
            'billing_sync_config' => $initialSyncConfig,
            'active_inflight' => $summary['active_inflight'] ?? 0,
            'max_concurrency' => $summary['max_concurrency'] ?? 4,
            'is_available_remote' => true,
            'locally_enabled' => $locallyEnabled,
            'last_synced_at' => $observedAt,
        ]);

        return $created;
    }

    /**
     * @param  array<string, mixed>|null  $rawPricing
     * @return array<string, mixed>|null
     */
    public static function normalizePricing(?array $rawPricing): ?array
    {
        if ($rawPricing === null || $rawPricing === []) {
            return null;
        }

        $normalized = $rawPricing;
        $currency = is_string($rawPricing['currency'] ?? null) ? strtoupper(trim($rawPricing['currency'])) : 'USD';
        $normalized['currency'] = $currency;
        if (! isset($normalized['schema_version'])) {
            $normalized['schema_version'] = 2;
        }

        $ratePairs = [
            ['input_per_1m', 'input_per_million_usd'],
            ['cached_input_per_1m', 'cached_input_per_million_usd'],
            ['cache_write_30m_per_1m', 'cache_write_30m_per_million_usd'],
            ['cache_write_12h_per_1m', 'cache_write_12h_per_million_usd'],
            ['output_per_1m', 'output_per_million_usd'],
            ['thinking_per_1m', 'thinking_per_million_usd'],
        ];

        foreach ($ratePairs as [$microKey, $usdKey]) {
            $micros = null;
            $usdMicros = null;
            $rawMicro = $rawPricing[$microKey] ?? null;
            $rawUsd = $rawPricing[$usdKey] ?? null;

            if ($rawMicro !== null) {
                if (is_int($rawMicro)) {
                    $micros = $rawMicro;
                } elseif (is_string($rawMicro) && preg_match('/^-?\d+$/D', trim($rawMicro)) === 1) {
                    $micros = (int) trim($rawMicro);
                } else {
                    throw new InvalidArgumentException("Invalid integer pricing rate for {$microKey}.");
                }
                if ($micros < 0) {
                    throw new InvalidArgumentException("Negative pricing rate for {$microKey}.");
                }
            }

            if ($rawUsd !== null && (! is_string($rawUsd) || trim($rawUsd) !== '')) {
                if (! is_string($rawUsd)) {
                    throw new InvalidArgumentException("Invalid USD pricing rate for {$usdKey}.");
                }
                $usd = FinancialAmount::normalize(trim($rawUsd));
                if (bccomp($usd, '1000000', 8) > 0 || bccomp($usd, bcadd($usd, '0', 6), 8) !== 0) {
                    throw new InvalidArgumentException("Pricing rate out of range for {$usdKey}.");
                }
                $usdMicros = (int) bcmul($usd, '1000000', 0);
            }

            if ($micros !== null && $usdMicros !== null && $micros !== $usdMicros) {
                throw new InvalidArgumentException("Conflicting pricing rates for {$microKey} and {$usdKey}.");
            }

            $resolvedMicros = $micros ?? $usdMicros;
            if ($resolvedMicros !== null) {
                $normalized[$microKey] = $resolvedMicros;
                $normalized[$usdKey] = bcdiv((string) $resolvedMicros, '1000000', 6);
            }
        }

        return $normalized;
    }

    /**
     * @param  array<string, mixed>|null  $pricing
     * @param  (callable(array<string, mixed>): void)|null  $meteredPricingValidator
     */
    public static function hasValidTargetLaunchPricing(
        string $billingMode,
        ?array $pricing,
        ?callable $meteredPricingValidator = null,
    ): bool {
        if ($billingMode === 'subscription_quota') {
            return true;
        }

        if ($billingMode !== 'metered_api' || $pricing === null || ! self::hasValidatedCanonicalPricing($pricing)) {
            return false;
        }

        if ($meteredPricingValidator !== null) {
            try {
                $meteredPricingValidator($pricing);

                return true;
            } catch (InvalidArgumentException) {
                return false;
            }
        }

        return true;
    }

    /** @param array<string, mixed>|null $pricing */
    public static function hasValidatedCanonicalPricing(?array $pricing): bool
    {
        if ($pricing === null || ($pricing['pricing_status'] ?? null) === 'unverified') {
            return false;
        }

        $currency = $pricing['currency'] ?? null;
        $input = $pricing['input_per_1m'] ?? null;
        $output = $pricing['output_per_1m'] ?? null;

        return is_string($currency)
            && preg_match('/^[A-Z]{3}$/D', $currency) === 1
            && is_int($input)
            && $input >= 0
            && is_int($output)
            && $output >= 0
            && ($input > 0 || $output > 0);
    }

    /**
     * @param  list<CatalogTarget>  $targets
     * @return array<string, array{status: string, cooldown_until: ?string, active_inflight: ?int, max_concurrency: ?int}>
     */
    private function summarizeAccounts(array $targets): array
    {
        /** @var array<string, array{availabilities: list<string>, cooldowns: list<string>, active_inflight: ?int, max_concurrency: ?int}> $grouped */
        $grouped = [];

        foreach ($targets as $target) {
            $accountId = $target['account_id'];
            $grouped[$accountId] ??= [
                'availabilities' => [],
                'cooldowns' => [],
                'active_inflight' => null,
                'max_concurrency' => null,
            ];
            $grouped[$accountId]['availabilities'][] = $target['availability'];
            if (is_string($target['cooldown_until']) && $target['cooldown_until'] !== '') {
                $grouped[$accountId]['cooldowns'][] = $target['cooldown_until'];
            }
            $summary = $target['quota_summary'] ?? null;
            if (is_array($summary)) {
                $grouped[$accountId]['active_inflight'] = max(
                    $grouped[$accountId]['active_inflight'] ?? 0,
                    $summary['active_inflight'],
                );
                $grouped[$accountId]['max_concurrency'] = max(1, $summary['max_concurrency']);
            }
        }

        $result = [];
        foreach ($grouped as $accountId => $data) {
            $availabilities = $data['availabilities'];
            $hasReady = in_array('ready', $availabilities, true) || in_array('busy', $availabilities, true);
            $allCooldown = ! $hasReady && ! in_array('auth_expired', $availabilities, true) && ! in_array('disabled', $availabilities, true);
            $allAuthExpired = array_values(array_unique($availabilities)) === ['auth_expired'];

            $status = match (true) {
                $hasReady, $allCooldown => 'active',
                $allAuthExpired => 'auth_expired',
                default => 'disabled',
            };

            $cooldownUntil = null;
            if ($allCooldown && $data['cooldowns'] !== []) {
                $cooldowns = $data['cooldowns'];
                usort($cooldowns, static fn (string $a, string $b): int => new DateTimeImmutable($a) <=> new DateTimeImmutable($b));
                $cooldownUntil = $cooldowns[0];
            }

            $result[$accountId] = [
                'status' => $status,
                'cooldown_until' => $cooldownUntil,
                'active_inflight' => $data['active_inflight'],
                'max_concurrency' => $data['max_concurrency'],
            ];
        }

        return $result;
    }

    private static function isVerifiedTierForMode(string $billingMode, string $tier): bool
    {
        return LlmAccount::isVerifiedTierForMode($billingMode, $tier);
    }

    /**
     * @param  QuotaSummary  $summary
     * @return array<string, mixed>
     */
    private function buildQuotaSnapshotRow(
        string $accountId,
        string $quotaGroup,
        array $summary,
        ?string $cooldownUntil,
        string $observedAt,
    ): array {
        $window5h = $this->parseQuotaWindow($summary['window_5h'] ?? null);
        $window7d = $this->parseQuotaWindow($summary['window_7d'] ?? null);
        $extraWindows = is_array($summary['extra_windows'] ?? null) ? $summary['extra_windows'] : [];

        return [
            'account_id' => $accountId,
            'quota_group' => $quotaGroup,
            'window_5h_state' => $window5h['state'],
            'window_5h_used_fraction' => $window5h['used_fraction'],
            'window_5h_resets_at' => $window5h['resets_at'],
            'window_7d_state' => $window7d['state'],
            'window_7d_used_fraction' => $window7d['used_fraction'],
            'window_7d_resets_at' => $window7d['resets_at'],
            'extra_windows' => CanonicalJson::encode($extraWindows),
            'daily_budget_used_micros' => self::usdStringToMicros($summary['daily_budget_used_usd'] ?? null, allowZero: true),
            'daily_budget_limit_micros' => self::usdStringToMicros($summary['daily_budget_limit_usd'] ?? null, allowZero: false),
            'cooldown_until' => $cooldownUntil,
            'probed_at' => $summary['probed_at'] ?? null,
            'synced_at' => $observedAt,
        ];
    }

    /**
     * @param  QuotaWindow|null  $window
     * @return array{state: string, used_fraction: ?float, resets_at: ?string}
     */
    private function parseQuotaWindow(?array $window): array
    {
        if ($window === null) {
            return ['state' => 'unknown', 'used_fraction' => null, 'resets_at' => null];
        }

        $rawState = strtolower($window['window_state']);
        $state = match ($rawState) {
            'active', 'exhausted', 'not_applicable', 'unknown' => $rawState,
            default => 'unknown',
        };

        $usedRatio = $window['used_ratio'] ?? null;
        $remainingRatio = $window['remaining_ratio'] ?? null;
        $parsedFraction = null;
        if ((is_int($usedRatio) || is_float($usedRatio)) && is_finite((float) $usedRatio)) {
            $parsedFraction = max(0.0, min(1.0, (float) $usedRatio));
        } elseif ((is_int($remainingRatio) || is_float($remainingRatio)) && is_finite((float) $remainingRatio)) {
            $remaining = max(0.0, min(1.0, (float) $remainingRatio));
            $parsedFraction = max(0.0, min(1.0, 1.0 - $remaining));
        }

        $usedFraction = null;
        if ($state === 'active') {
            if ($parsedFraction === null) {
                $state = 'unknown';
            } else {
                $usedFraction = $parsedFraction;
            }
        } elseif ($state === 'exhausted') {
            $usedFraction = $parsedFraction ?? 1.0;
        }

        return [
            'state' => $state,
            'used_fraction' => $usedFraction,
            'resets_at' => $window['resets_at'] ?? null,
        ];
    }

    /**
     * Separates local account cooldown from remote catalog-derived cooldown so a newly available
     * model in a newer catalog revision immediately clears stale remote cooldown while preserving
     * active local cooldowns.
     *
     * @return array{0: ?string, 1: array<string, mixed>|null}
     */
    private static function recomputeAccountCooldown(LlmAccount $existing, ?string $remoteCooldown, CarbonImmutable $now): array
    {
        $syncConfig = is_array($existing->billing_sync_config) ? $existing->billing_sync_config : [];
        $cooldowns = is_array($syncConfig['cooldowns'] ?? null) ? $syncConfig['cooldowns'] : [];

        $localFuture = null;
        if (is_string($cooldowns['local_until'] ?? null) && trim($cooldowns['local_until']) !== '') {
            $parsedLocal = CarbonImmutable::parse($cooldowns['local_until'])->utc();
            if ($parsedLocal->gt($now)) {
                $localFuture = $parsedLocal;
            }
        } elseif (! array_key_exists('cooldowns', $syncConfig)
            && $existing->cooldown_until !== null
            && $existing->cooldown_until->gt($now)
            && is_string($existing->status_reason)
            && trim($existing->status_reason) !== '') {
            // Backward compatibility for accounts with a pre-existing local cooldown recorded before separated tracking.
            $localFuture = $existing->cooldown_until->utc();
        }

        $remoteFuture = null;
        if ($remoteCooldown !== null && trim($remoteCooldown) !== '') {
            $parsedRemote = CarbonImmutable::parse($remoteCooldown)->utc();
            if ($parsedRemote->gt($now)) {
                $remoteFuture = $parsedRemote;
            }
        }

        if ($localFuture === null && $remoteFuture === null) {
            unset($syncConfig['cooldowns']);

            return [null, $syncConfig === [] ? null : $syncConfig];
        }

        $syncConfig['cooldowns'] = [
            'local_until' => $localFuture?->toIso8601String(),
            'remote_until' => $remoteFuture?->toIso8601String(),
        ];

        $effective = match (true) {
            $localFuture === null => $remoteFuture,
            $remoteFuture === null => $localFuture,
            default => $localFuture->gt($remoteFuture) ? $localFuture : $remoteFuture,
        };

        return [$effective->toIso8601String(), $syncConfig];
    }

    private static function mergeFutureCooldown(?CarbonImmutable $existingCooldown, ?string $remoteCooldown, CarbonImmutable $now): ?string
    {
        $existingFuture = $existingCooldown !== null && $existingCooldown->gt($now)
            ? $existingCooldown->utc()
            : null;

        $remoteParsed = null;
        if ($remoteCooldown !== null && trim($remoteCooldown) !== '') {
            $remoteParsed = CarbonImmutable::parse($remoteCooldown)->utc();
        }

        if ($existingFuture === null) {
            return $remoteCooldown;
        }

        if ($remoteParsed === null || $existingFuture->gt($remoteParsed)) {
            return $existingFuture->toIso8601String();
        }

        return $remoteCooldown;
    }

    private static function usdStringToMicros(?string $usd, bool $allowZero): ?int
    {
        if ($usd === null || trim($usd) === '') {
            return null;
        }

        $normalized = FinancialAmount::normalize(trim($usd));
        $micros = CostMath::usdStringToMicros($normalized);

        if ($micros < 0 || (! $allowZero && $micros === 0)) {
            return null;
        }

        return $micros;
    }

    private static function resolveContextWindowOverride(string $provider, string $modelId): ?int
    {
        if ($provider === 'agy') {
            return 512_000;
        }

        if ($provider === 'codex' && $modelId === 'gpt-6.1-sol') {
            return 500_000;
        }

        return null;
    }

    /**
     * @param  CatalogTarget  $target
     * @param  array<string, mixed>|null  $normalizedPricing
     */
    private function resolveOrCreateModel(array $target, ?array $normalizedPricing): LlmModel
    {
        $connName = $this->options->connection;

        /** @var LlmModel|null $existing */
        $existing = LlmModel::on($connName)->where('model_key', $target['model_id'])->first();
        if ($existing !== null) {
            return $existing;
        }

        $rawProvider = strtolower(trim($target['provider']));
        $vendor = match ($rawProvider) {
            'agy' => 'gemini',
            'codex' => 'openai',
            '' => throw new InvalidArgumentException('Remote model provider cannot be empty.'),
            default => $rawProvider,
        };

        /** @var LlmModel $created */
        $created = LlmModel::on($connName)->create([
            'model_key' => $target['model_id'],
            'vendor' => $vendor,
            'display_name' => $target['display_name'],
            'complexity_tier' => 'medium',
            'context_window_tokens' => 1_048_576,
            'max_output_tokens' => 65_536,
            'allowed_efforts' => $target['allowed_efforts'],
            'default_effort' => $target['default_effort'],
            'capabilities' => $target['capabilities'],
            'pricing' => $normalizedPricing ?? [
                'schema_version' => 2,
                'currency' => 'USD',
                'pricing_status' => 'unverified',
            ],
            'is_active' => false,
            'sort_order' => 100,
        ]);

        return $created;
    }

    private function db(): Connection
    {
        return DB::connection($this->options->connection);
    }
}
