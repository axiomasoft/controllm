<?php

declare(strict_types=1);

namespace ControLlm\Application\Billing;

use Carbon\CarbonImmutable;
use ControLlm\Configuration\ControLlmOptions;
use ControLlm\Contracts\Events\LlmAlertNotifier;
use ControLlm\Contracts\Events\LlmIncidentGateway;
use ControLlm\Contracts\Security\CredentialResolver;
use ControLlm\Contracts\Settings\RoutingSettingsProvider;
use ControLlm\Domain\Dto\Billing\BillingSyncResult;
use ControLlm\Domain\Dto\Billing\OpenAiCostBucket;
use ControLlm\Domain\Dto\Requests\CostMath;
use ControLlm\Domain\Dto\Requests\FinancialAmount;
use ControLlm\Errors\CurrencyConversionUnavailableException;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use ControLlm\Infrastructure\Repositories\Catalog\LlmAccountRepository;
use ControLlm\Infrastructure\Security\DefaultSecretRedactor;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use OverflowException;
use Packman\Attributes\Api;
use Psr\Log\LoggerInterface;
use SensitiveParameter;
use Throwable;

/**
 * Reconciles OpenAI organization costs via {@see OpenAiCostsClient} and enforces
 * 10-minute, hourly, daily, balance, global daily, and unknown-exposure spend guards.
 */
#[Api(since: '1.0')]
final readonly class ProviderBillingSyncService
{
    public function __construct(
        private OpenAiCostsClient $openAiCosts,
        private LlmAccountRepository $accounts,
        private AccountSpendWindowReader $spendReader,
        private RoutingSettingsProvider $settings,
        private ?LlmAlertNotifier $alerts = null,
        private ?LlmIncidentGateway $incidents = null,
        private ?CredentialResolver $credentials = null,
        private ?LoggerInterface $logger = null,
        private ControLlmOptions $options = new ControLlmOptions,
        private BudgetGuardPolicy $budgetPolicy = new BudgetGuardPolicy,
    ) {}

    public function sync(int $windowDays = 7, #[SensitiveParameter] ?string $openAiAdminKey = null, ?CarbonImmutable $now = null): BillingSyncResult
    {
        if ($windowDays < 1 || $windowDays > 180) {
            throw new InvalidArgumentException('Billing sync window days must be between 1 and 180.');
        }

        $clock = ($now ?? CarbonImmutable::now('UTC'))->utc();
        $budgetSettings = $this->budgetPolicy->resolve($this->settings);

        $adminKey = $openAiAdminKey ?? $this->credentials?->resolve('openai_admin');
        $hasAdminKey = is_string($adminKey) && trim($adminKey) !== '';

        $openAiSynced = false;
        $openAiReportedTotalMicros = 0;
        /** @var list<string> $reconciledAccountIds */
        $reconciledAccountIds = [];
        /** @var list<string> $driftAccountIds */
        $driftAccountIds = [];
        $openAiSyncError = null;

        if ($hasAdminKey) {
            try {
                [$openAiSynced, $openAiReportedTotalMicros, $reconciledAccountIds, $driftAccountIds] = $this->reconcileOpenAiAccounts(
                    adminKey: trim($adminKey),
                    windowDays: $windowDays,
                    clock: $clock,
                    driftWarnPct: $budgetSettings['billing_reconcile_drift_warn_pct'],
                );
            } catch (Throwable $failure) {
                $openAiSyncError = DefaultSecretRedactor::text($failure->getMessage());
                if ($openAiSyncError === '') {
                    $openAiSyncError = $failure::class;
                }

                try {
                    $this->logger?->warning('llm.openai_billing_sync_failed', [
                        'exception' => $failure::class,
                        'message' => $openAiSyncError,
                    ]);
                } catch (Throwable) {
                }
            }
        }

        ['paused' => $pausedAccountIds, 'low_balance' => $lowBalanceAccountIds] = $this->runSpendGuard($clock);

        return new BillingSyncResult(
            windowDays: $windowDays,
            openAiSynced: $openAiSynced,
            openAiReportedTotalMicros: $openAiReportedTotalMicros,
            reconciledAccountIds: $reconciledAccountIds,
            driftAccountIds: $driftAccountIds,
            pausedAccountIds: $pausedAccountIds,
            lowBalanceAccountIds: $lowBalanceAccountIds,
            openAiSyncError: $openAiSyncError,
        );
    }

    /**
     * Enforces balance, 10-minute, hourly, daily, global daily, and unknown-exposure limits
     * across active metered accounts using exact BCMath arithmetic.
     *
     * @return array{paused: list<string>, low_balance: list<string>}
     */
    public function runSpendGuard(?CarbonImmutable $now = null): array
    {
        $clock = ($now ?? CarbonImmutable::now('UTC'))->utc();
        $this->accounts->reactivateExpiredQuotaExhausted($clock);
        $budgetSettings = $this->budgetPolicy->resolve($this->settings);

        $lowWarnMicros = (string) CostMath::usdStringToMicros(FinancialAmount::normalize($budgetSettings['low_balance_warn_usd']));
        $lowCritMicros = (string) CostMath::usdStringToMicros(FinancialAmount::normalize($budgetSettings['low_balance_critical_usd']));
        $globalDailyCapMicros = (string) CostMath::usdStringToMicros(FinancialAmount::normalize($budgetSettings['global_daily_spend_cap_usd']));
        $unknownExposureCapMicros = (string) CostMath::usdStringToMicros(FinancialAmount::normalize($budgetSettings['unknown_exposure_cap_usd']));
        $connName = $this->options->connection;

        $accountsQuery = LlmAccount::on($connName)
            ->with(['provider', 'quotaSnapshots'])
            ->where('billing_mode', 'metered_api')
            ->where('status', 'active')
            ->where('locally_enabled', true);
        $accountsQuery->getQuery()->orderBy('label');
        /** @var EloquentCollection<int, LlmAccount> $accounts */
        $accounts = $accountsQuery->get();

        /** @var list<string> $paused */
        $paused = [];
        /** @var list<string> $lowBalance */
        $lowBalance = [];

        foreach ($accounts as $account) {
            $freshStatus = LlmAccount::on($connName)->whereKey($account->id)->value('status');
            if ($freshStatus !== 'active') {
                continue;
            }

            try {
                $remainingMicros = $this->spendReader->accountRemainingMicros($account);
                if ($remainingMicros !== null) {
                    if (bccomp($remainingMicros, '0', 0) <= 0) {
                        if ($account->billing_group_id !== null && $account->billing_group_id !== '') {
                            $this->accounts->markBillingGroupBalanceExhausted($account->id, 'balance_exhausted_guard', $account->billing_group_id);
                        } else {
                            $this->accounts->markAccountBalanceExhausted($account->id, 'balance_exhausted_guard');
                        }
                        $paused[] = $account->id;
                        $this->alerts?->notifySpendGuardPaused(
                            dedupKey: 'spend_guard_balance:'.(($account->billing_group_id !== null && $account->billing_group_id !== '') ? $account->billing_group_id : $account->id),
                            title: "Account deposit exhausted: {$account->label}",
                            details: sprintf(
                                'Remaining balance %s <= $0.00; account%s paused.',
                                self::formatUsd($remainingMicros),
                                $account->billing_group_id !== null && $account->billing_group_id !== '' ? " and billing group {$account->billing_group_id}" : '',
                            ),
                        );

                        continue;
                    }

                    if (bccomp($remainingMicros, $lowCritMicros, 0) <= 0) {
                        $lowBalance[] = $account->id;
                        $this->alerts?->notifyLowBalance($account->id, $account->label, bcdiv($remainingMicros, '1000000', 2), critical: true);
                    } elseif (bccomp($remainingMicros, $lowWarnMicros, 0) <= 0) {
                        $lowBalance[] = $account->id;
                        $this->alerts?->notifyLowBalance($account->id, $account->label, bcdiv($remainingMicros, '1000000', 2), critical: false);
                    }
                }

                if ($account->ten_min_spend_guard_micros !== null) {
                    $tenMinSpent = $this->spendReader->accountTenMinSpentMicros($account, $clock);
                    $guardLimit = (string) $account->ten_min_spend_guard_micros;
                    if (bccomp($tenMinSpent, $guardLimit, 0) >= 0) {
                        $this->accounts->markSpendLimitExceeded($account->id, 'ten_min_spend_guard_exceeded', $account->billing_group_id);
                        $paused[] = $account->id;
                        $this->alerts?->notifySpendGuardPaused(
                            dedupKey: 'ten_min_spend_guard:'.(($account->billing_group_id !== null && $account->billing_group_id !== '') ? $account->billing_group_id : $account->id),
                            title: "10-minute spend guard triggered for {$account->label}",
                            details: sprintf('10-minute spend %s >= threshold %s; account paused.', self::formatUsd($tenMinSpent), self::formatUsd($guardLimit)),
                        );

                        continue;
                    }
                }

                $hourlyGuard = $this->extractHourlyBudgetMicros($account);
                if ($hourlyGuard !== null) {
                    $hourlySpent = $this->spendReader->accountHourlySpentMicros($account, $clock);
                    if (bccomp($hourlySpent, $hourlyGuard, 0) >= 0) {
                        $this->accounts->markSpendLimitExceeded($account->id, 'hourly_budget_exceeded');
                        $paused[] = $account->id;
                        $this->alerts?->notifySpendGuardPaused(
                            dedupKey: 'hourly_spend_guard:'.$account->id,
                            title: "Hourly budget exceeded for {$account->label}",
                            details: sprintf('Hourly spend %s >= limit %s; account paused.', self::formatUsd($hourlySpent), self::formatUsd($hourlyGuard)),
                        );

                        continue;
                    }
                }

                if ($account->daily_budget_micros !== null) {
                    $dailySpent = $this->spendReader->accountDailySpentMicros($account, $clock);
                    $dailyLimit = (string) $account->daily_budget_micros;
                    if (bccomp($dailySpent, $dailyLimit, 0) >= 0) {
                        $this->accounts->markSpendLimitExceeded($account->id, 'daily_budget_exceeded');
                        $paused[] = $account->id;
                        $this->alerts?->notifySpendGuardPaused(
                            dedupKey: 'daily_budget_guard:'.$account->id,
                            title: "Daily budget exceeded for {$account->label}",
                            details: sprintf('Daily spend %s >= limit %s; account paused.', self::formatUsd($dailySpent), self::formatUsd($dailyLimit)),
                        );
                    }
                }
            } catch (CurrencyConversionUnavailableException $conversionError) {
                $this->reportUnconvertibleSpend(
                    event: 'llm.account_spend_unsupported_currency',
                    dedupKey: 'account_spend_unsupported_currency:'.$account->id,
                    title: "Account spend in unconvertible currency: {$account->label}",
                    context: ['account_id' => $account->id, 'account_label' => $account->label],
                    exception: $conversionError,
                );
            }
        }

        $globalDailySpent = null;
        try {
            $globalDailySpent = $this->spendReader->globalDailySpentMicros($clock);
        } catch (CurrencyConversionUnavailableException $conversionError) {
            $globalDailySpent = $conversionError->convertibleUsdMicros;
            $this->reportUnconvertibleSpend(
                event: 'llm.global_daily_spend_unsupported_currency',
                dedupKey: 'global_daily_spend_unsupported_currency',
                title: 'Global daily LLM spend includes unconvertible currency',
                context: ['scope' => 'global_daily'],
                exception: $conversionError,
            );
        }

        if (bccomp($globalDailySpent, $globalDailyCapMicros, 0) >= 0) {
            /** @var EloquentCollection<int, LlmAccount> $remainingActive */
            $remainingActive = LlmAccount::on($connName)
                ->where('billing_mode', 'metered_api')
                ->where('status', 'active')
                ->where('locally_enabled', true)
                ->get();

            foreach ($remainingActive as $account) {
                $this->accounts->markSpendLimitExceeded($account->id, 'global_daily_spend_cap_exceeded');
                $paused[] = $account->id;
            }

            if ($remainingActive->isNotEmpty()) {
                $this->alerts?->notifySpendGuardPaused(
                    dedupKey: 'global_daily_spend_cap_exceeded',
                    title: 'Global daily LLM spend cap exceeded',
                    details: sprintf('Global daily spend %s >= cap %s; metered API accounts paused.', self::formatUsd($globalDailySpent), self::formatUsd($globalDailyCapMicros)),
                );
            }
        }

        $usdToRubRate = $budgetSettings['usd_to_rub_rate'];
        foreach ($this->spendReader->unknownExposureByAccountCurrency() as $exposure) {
            $nativeAmount = FinancialAmount::normalize(bcdiv($exposure['amount_micros'], '1000000', 8));
            $normalizedUsdMicros = UsdCurrencyConverter::toUsdMicros(
                $nativeAmount,
                $exposure['currency'],
                $usdToRubRate,
                ceil: true,
            );
            if ($normalizedUsdMicros === null) {
                if (bccomp($exposure['amount_micros'], '0', 0) > 0) {
                    try {
                        $this->logger?->warning('llm.unknown_exposure_unsupported_currency', [
                            'account_id' => $exposure['account_id'],
                            'currency' => $exposure['currency'],
                            'amount_micros' => $exposure['amount_micros'],
                        ]);
                    } catch (Throwable) {
                    }
                    $this->alerts?->notifySpendGuardPaused(
                        dedupKey: sprintf('unknown_exposure_unsupported_currency:%s:%s', $exposure['account_id'], $exposure['currency']),
                        title: sprintf('LLM unknown exposure in unconvertible currency (%s / %s)', $exposure['account_id'], $exposure['currency']),
                        details: sprintf(
                            'Unresolved unknown reservations for (%s, %s): %s %s cannot be converted to USD.',
                            $exposure['account_id'],
                            $exposure['currency'],
                            bcdiv($exposure['amount_micros'], '1000000', 2),
                            $exposure['currency'],
                        ),
                    );
                }

                continue;
            }
            if (bccomp($normalizedUsdMicros, $unknownExposureCapMicros, 0) >= 0) {
                $formattedExposure = $exposure['currency'] === 'USD'
                    ? self::formatUsd($exposure['amount_micros'])
                    : sprintf('%s %s (%s)', bcdiv($exposure['amount_micros'], '1000000', 2), $exposure['currency'], self::formatUsd($normalizedUsdMicros));

                $this->alerts?->notifySpendGuardPaused(
                    dedupKey: sprintf('unknown_exposure_cap_exceeded:%s:%s', $exposure['account_id'], $exposure['currency']),
                    title: sprintf('LLM unknown exposure cap exceeded (%s / %s)', $exposure['account_id'], $exposure['currency']),
                    details: sprintf(
                        'Unresolved unknown reservations for (%s, %s): %s >= threshold %s.',
                        $exposure['account_id'],
                        $exposure['currency'],
                        $formattedExposure,
                        self::formatUsd($unknownExposureCapMicros),
                    ),
                );
            }
        }

        $uniquePaused = array_values(array_unique($paused));
        if ($uniquePaused !== [] && $this->incidents !== null) {
            $remainingQuery = LlmAccount::on($connName)
                ->whereHas('provider', static fn ($query) => $query->where('is_active', true));
            (new LlmAccount)->scopeSelectable($remainingQuery);
            $hasRemaining = $remainingQuery->getQuery()->exists();
            if (! $hasRemaining) {
                try {
                    $pausedScopes = $this->incidents->pauseAnalysisScopes(
                        'No active LLM accounts remaining after spend guard pause.',
                    );
                    $this->incidents->openAllRoutesExhausted([
                        'source' => 'billing_spend_guard',
                        'paused_account_count' => count($uniquePaused),
                        'paused_scopes' => implode(',', $pausedScopes),
                    ]);
                } catch (Throwable) {
                }
            }
        }

        return [
            'paused' => $uniquePaused,
            'low_balance' => array_values(array_unique($lowBalance)),
        ];
    }

    /**
     * @return array{0: bool, 1: int, 2: list<string>, 3: list<string>}
     */
    private function reconcileOpenAiAccounts(
        #[SensitiveParameter] string $adminKey,
        int $windowDays,
        CarbonImmutable $clock,
        float $driftWarnPct,
    ): array {
        $connName = $this->options->connection;
        $db = DB::connection($connName);

        $openAiQuery = LlmAccount::on($connName)
            ->with('provider')
            ->where('billing_mode', 'metered_api')
            ->whereHas('provider', static function ($query): void {
                $query->where('code', 'openai');
            });
        $openAiQuery->getQuery()->orderBy('label');
        /** @var EloquentCollection<int, LlmAccount> $openAiAccounts */
        $openAiAccounts = $openAiQuery->get();

        if ($openAiAccounts->isEmpty()) {
            return [false, 0, [], []];
        }

        $report = $this->openAiCosts->fetchSlidingWindowCosts(
            adminKey: $adminKey,
            asOf: $clock,
            windowDays: $windowDays,
        );

        $windowStart = $clock->subDays($windowDays);
        $reconciled = [];
        $drifted = [];
        $warnPctStr = number_format($driftWarnPct, 4, '.', '');
        $singleUnfilteredAccount = $openAiAccounts->count() === 1;

        foreach ($openAiAccounts as $account) {
            $syncConfig = is_array($account->billing_sync_config) ? $account->billing_sync_config : [];
            $apiKeyId = is_string($syncConfig['api_key_id'] ?? null) && $syncConfig['api_key_id'] !== ''
                ? $syncConfig['api_key_id']
                : null;
            $projectId = is_string($syncConfig['project_id'] ?? null) && $syncConfig['project_id'] !== ''
                ? $syncConfig['project_id']
                : null;

            if ($apiKeyId === null && $projectId === null && ! $singleUnfilteredAccount) {
                continue;
            }

            /** @var array<string, numeric-string> $windowDayUsd */
            $windowDayUsd = [];
            $reportedWindowUsd = '0';

            foreach ($report->buckets as $bucket) {
                $bucketUsd = $this->attributeBucketUsd($bucket, $apiKeyId, $projectId, $singleUnfilteredAccount);
                $reportedWindowUsd = self::exactAdd($reportedWindowUsd, $bucketUsd);
                $windowDayUsd[$bucket->dayUtc] = self::exactAdd($windowDayUsd[$bucket->dayUtc] ?? '0', $bucketUsd);
            }

            $reportedWindowMicros = (string) CostMath::usdStringToMicros($reportedWindowUsd);

            $merged = $db->transaction(static function () use ($connName, $account, $windowDayUsd, $clock): ?LlmAccount {
                $lockQuery = LlmAccount::on($connName);
                $lockQuery->getQuery()->lockForUpdate();
                /** @var LlmAccount|null $lockedAccount */
                $lockedAccount = $lockQuery->find($account->id);
                if ($lockedAccount === null) {
                    return null;
                }

                $lockedConfig = is_array($lockedAccount->billing_sync_config) ? $lockedAccount->billing_sync_config : [];
                /** @var array<array-key, mixed> $existingBuckets */
                $existingBuckets = is_array($lockedConfig['daily_cost_buckets'] ?? null) ? $lockedConfig['daily_cost_buckets'] : [];
                $updatedBuckets = [];
                $existingBucketTotalMicros = '0';
                foreach ($existingBuckets as $dayKey => $microVal) {
                    if (is_string($dayKey) && is_numeric($microVal)) {
                        $val = max(0, (int) $microVal);
                        $updatedBuckets[$dayKey] = $val;
                        $existingBucketTotalMicros = bcadd($existingBucketTotalMicros, (string) $val, 0);
                    }
                }

                foreach ($windowDayUsd as $day => $dayUsd) {
                    $dayMicros = CostMath::usdStringToMicros($dayUsd);
                    $prevDayMicros = $updatedBuckets[$day] ?? 0;
                    $updatedBuckets[$day] = max($prevDayMicros, $dayMicros);
                }
                ksort($updatedBuckets);

                $bucketTotalMicros = '0';
                foreach ($updatedBuckets as $dayMicros) {
                    $bucketTotalMicros = bcadd($bucketTotalMicros, (string) $dayMicros, 0);
                }

                $existingReported = (string) ($lockedAccount->provider_reported_spent_micros ?? 0);
                if (array_key_exists('reconciled_opening_micros', $lockedConfig) && is_numeric($lockedConfig['reconciled_opening_micros'])) {
                    $openingMicros = (string) max(0, (int) $lockedConfig['reconciled_opening_micros']);
                } else {
                    $baseline = $existingBuckets === [] ? '0' : $existingBucketTotalMicros;
                    $openingMicros = bccomp($existingReported, $baseline, 0) > 0
                        ? bcsub($existingReported, $baseline, 0)
                        : '0';
                    $lockedConfig['reconciled_opening_micros'] = (int) $openingMicros;
                }

                $nextReported = bcadd($openingMicros, $bucketTotalMicros, 0);
                if (bccomp($nextReported, (string) PHP_INT_MAX, 0) > 0) {
                    throw new OverflowException('Provider-reported spend exceeds 64-bit integer microUSD range.');
                }

                $lockedConfig['daily_cost_buckets'] = $updatedBuckets;
                $lockedAccount->provider_reported_spent_micros = (int) $nextReported;
                $lockedAccount->provider_spend_synced_at = $clock;
                $lockedAccount->billing_sync_config = $lockedConfig;
                $lockedAccount->save();

                return $lockedAccount;
            });

            if ($merged === null) {
                continue;
            }
            $reconciled[] = $merged->id;

            try {
                $windowLedgerMicros = $this->spendReader->accountWindowLedgerSpentMicros($account, $windowStart, $clock);
            } catch (CurrencyConversionUnavailableException $conversionError) {
                $this->reportUnconvertibleSpend(
                    event: 'llm.openai_reconcile_unsupported_currency',
                    dedupKey: 'openai_reconcile_unsupported_currency:'.$account->id,
                    title: "OpenAI reconciliation skipped unconvertible currency for {$account->label}",
                    context: ['account_id' => $account->id, 'account_label' => $account->label],
                    exception: $conversionError,
                );

                continue;
            }
            $base = bccomp($windowLedgerMicros, $reportedWindowMicros, 0) >= 0
                ? $windowLedgerMicros
                : $reportedWindowMicros;

            if (bccomp($base, '0', 0) > 0) {
                $absDelta = bccomp($reportedWindowMicros, $windowLedgerMicros, 0) >= 0
                    ? bcsub($reportedWindowMicros, $windowLedgerMicros, 0)
                    : bcsub($windowLedgerMicros, $reportedWindowMicros, 0);
                $driftPct = bcmul(bcdiv($absDelta, $base, 6), '100', 4);

                if (bccomp($driftPct, $warnPctStr, 4) > 0) {
                    $drifted[] = $account->id;
                    $this->alerts?->notifyBillingDriftWarning(
                        accountId: $account->id,
                        accountLabel: $account->label,
                        driftPct: bcdiv($driftPct, '1', 2),
                        ledgerUsd: bcdiv($windowLedgerMicros, '1000000', 4),
                        providerUsd: bcdiv($reportedWindowMicros, '1000000', 4),
                    );
                }
            }
        }

        return [true, $report->totalCostMicros, $reconciled, $drifted];
    }

    /**
     * @return numeric-string|null
     */
    private function extractHourlyBudgetMicros(LlmAccount $account): ?string
    {
        $syncConfig = $account->billing_sync_config;
        if (! is_array($syncConfig)) {
            return null;
        }

        $raw = $syncConfig['hourly_budget_micros'] ?? null;
        if (is_int($raw) && $raw > 0) {
            return (string) $raw;
        }
        if (is_string($raw) && preg_match('/^[1-9]\d*$/D', $raw) === 1 && is_numeric($raw)) {
            return $raw;
        }

        return null;
    }

    /**
     * @return numeric-string
     */
    private function attributeBucketUsd(
        OpenAiCostBucket $bucket,
        ?string $apiKeyId,
        ?string $projectId,
        bool $singleUnfilteredAccount,
    ): string {
        /** @var numeric-string $sum */
        $sum = '0';
        foreach ($bucket->results as $item) {
            if ($apiKeyId !== null) {
                if ($item->apiKeyId !== $apiKeyId) {
                    continue;
                }
            } elseif ($projectId !== null) {
                if ($item->projectId !== $projectId) {
                    continue;
                }
            } elseif (! $singleUnfilteredAccount) {
                continue;
            }

            $sum = self::exactAdd($sum, $item->amountUsd);
        }

        return $sum;
    }

    /**
     * @param  numeric-string  $left
     * @param  numeric-string  $right
     * @return numeric-string
     */
    private static function exactAdd(string $left, string $right): string
    {
        $scale = max(self::decimalScale($left), self::decimalScale($right));

        return bcadd($left, $right, $scale);
    }

    private static function decimalScale(string $value): int
    {
        $pos = strpos($value, '.');

        return $pos === false ? 0 : strlen($value) - $pos - 1;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function reportUnconvertibleSpend(
        string $event,
        string $dedupKey,
        string $title,
        array $context,
        CurrencyConversionUnavailableException $exception,
    ): void {
        $parts = [];
        foreach ($exception->unconvertibleAmounts as $currency => $amount) {
            $parts[] = sprintf('%s %s', bcdiv($amount, '1', 2), $currency);
        }
        $summary = implode(', ', $parts);

        try {
            $this->logger?->warning($event, [
                ...$context,
                'unconvertible_amounts' => $exception->unconvertibleAmounts,
                'convertible_usd_micros' => $exception->convertibleUsdMicros,
            ]);
        } catch (Throwable) {
        }

        $this->alerts?->notifySpendGuardPaused(
            dedupKey: $dedupKey,
            title: $title,
            details: sprintf(
                'Ledger contains non-zero spend in currencies without USD conversion (%s); USD-denominated limits fail closed until resolved.',
                $summary,
            ),
        );
    }

    /**
     * @param  numeric-string  $micros
     */
    private static function formatUsd(string $micros): string
    {
        return '$'.bcdiv($micros, '1000000', 4);
    }
}
