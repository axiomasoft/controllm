<?php

declare(strict_types=1);

namespace ControLlm\Application\Routing;

use Carbon\CarbonImmutable;
use ControLlm\Application\Billing\AccountSpendWindowReader;
use ControLlm\Application\Billing\BudgetGuardPolicy;
use ControLlm\Application\Execution\ReceiptPolicies;
use ControLlm\Application\Providers\GeminiAssetReceiptPolicy;
use ControLlm\Application\Providers\ProviderDriverRegistry;
use ControLlm\Application\Routing\Budget\QuotaWindowCheck;
use ControLlm\Application\Routing\Budget\SpendBudgetCheck;
use ControLlm\Configuration\ControLlmOptions;
use ControLlm\Contracts\Events\LlmAlertNotifier;
use ControLlm\Contracts\Events\LlmIncidentGateway;
use ControLlm\Contracts\Settings\RoutingSettingsProvider;
use ControLlm\Database\SchemaTables;
use ControLlm\Domain\Dto\Requests\CostMath;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\ProviderErrorClassification;
use ControLlm\Domain\Dto\Requests\VerifiedReceipt;
use ControLlm\Domain\Dto\Routing\AllTargetsExhausted;
use ControLlm\Domain\Dto\Routing\FailoverExecutionFailure;
use ControLlm\Domain\Dto\Routing\ResolvedExecutionTarget;
use ControLlm\Domain\Dto\Routing\RoutingContext;
use ControLlm\Domain\Dto\Routing\TargetCandidate;
use ControLlm\Domain\Dto\Routing\TargetSelectionRequest;
use ControLlm\Domain\Enums\ProviderErrorKind;
use ControLlm\Domain\Enums\PurposeAliasContext;
use ControLlm\Infrastructure\Database\DatabaseClock;
use ControLlm\Infrastructure\Eloquent\ExecutionTarget;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use ControLlm\Infrastructure\Eloquent\LlmAccountQuotaSnapshot;
use ControLlm\Infrastructure\Eloquent\LlmModel;
use ControLlm\Infrastructure\Eloquent\LlmRoutingPolicy;
use ControLlm\Infrastructure\Repositories\Catalog\LlmAccountRepository;
use ControLlm\Infrastructure\Repositories\Catalog\LlmRoutingPolicyRepository;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use OverflowException;
use Packman\Attributes\Api;

/**
 * Policy- and FinOps-aware execution target selector executing Static Packman routing slots
 * before database locks and Locked quota/spend checks inside canonical PostgreSQL lock order.
 */
#[Api(since: '1.0')]
final readonly class SmartTargetResolver
{
    private const int MAX_RETRY_HORIZON_SECONDS = 300;

    private RoutingRulePipeline $pipeline;

    private QuotaWindowCheck $quotaCheck;

    private SpendBudgetCheck $spendCheck;

    private PricingSnapshotFactory $pricingFactory;

    private FailureDispositionHandler $failureHandler;

    public function __construct(
        private LlmRoutingPolicyRepository $policies,
        private LlmAccountRepository $accounts,
        private AccountSpendWindowReader $spendReader,
        private RoutingSettingsProvider $settings,
        private ReceiptPolicies $receiptPolicies,
        private ?LlmAlertNotifier $alerts = null,
        private ?LlmIncidentGateway $incidents = null,
        private ControLlmOptions $options = new ControLlmOptions,
        private BudgetGuardPolicy $budgetPolicy = new BudgetGuardPolicy,
        ?RoutingRulePipeline $pipeline = null,
        ?QuotaWindowCheck $quotaCheck = null,
        ?SpendBudgetCheck $spendCheck = null,
        ?PricingSnapshotFactory $pricingFactory = null,
        ?FailureDispositionHandler $failureHandler = null,
        private ?ProviderDriverRegistry $drivers = null,
    ) {
        $this->pipeline = $pipeline ?? new RoutingRulePipeline($this->options->routing);
        $this->quotaCheck = $quotaCheck ?? new QuotaWindowCheck;
        $this->spendCheck = $spendCheck ?? new SpendBudgetCheck($this->spendReader);
        $this->pricingFactory = $pricingFactory ?? new PricingSnapshotFactory($this->drivers);
        $this->failureHandler = $failureHandler ?? new FailureDispositionHandler(
            accounts: $this->accounts,
            spendReader: $this->spendReader,
            settings: $this->settings,
            receiptPolicies: $this->receiptPolicies,
            alerts: $this->alerts,
            incidents: $this->incidents,
            options: $this->options,
            budgetPolicy: $this->budgetPolicy,
        );
    }

    public function resolve(TargetSelectionRequest $request, ?CarbonImmutable $now = null): ResolvedExecutionTarget|AllTargetsExhausted
    {
        $clock = ($now ?? DatabaseClock::now($this->db()))->utc();
        $routingSettings = $this->settings->routing();
        $budgetSettings = $this->budgetPolicy->resolve($this->settings);

        $this->accounts->reactivateExpiredQuotaExhausted($clock);
        $staticPlan = $this->prepareStaticPlan($request, $routingSettings);
        /** @var array<string, LlmAccount> $missingBudgetAlerts */
        $missingBudgetAlerts = [];
        /** @var array<string, LlmAccount> $unsupportedCurrencyAlerts */
        $unsupportedCurrencyAlerts = [];

        $result = $this->evaluateLockedPlan(
            request: $request,
            staticPlan: $staticPlan,
            clock: $clock,
            routingSettings: $routingSettings,
            budgetSettings: $budgetSettings,
            lockForReservation: false,
            missingBudgetAlerts: $missingBudgetAlerts,
            unsupportedCurrencyAlerts: $unsupportedCurrencyAlerts,
        );

        $this->emitMissingBudgetAccountAlerts($missingBudgetAlerts);
        $this->emitUnsupportedCurrencyAlerts($unsupportedCurrencyAlerts);

        if ($result instanceof ResolvedExecutionTarget) {
            return $result;
        }

        return $this->failureHandler->handleAllExhausted(
            $request,
            $result['policies'],
            $result['targets'],
            $result['rejections'],
            $result['clock'],
        );
    }

    /**
     * Evaluates Static routing slots BEFORE acquiring any advisory/row locks, then executes
     * Locked quota/spend checks and `$reserveCallback` in canonical PostgreSQL lock order:
     * global_budget advisory lock -> spend_scope advisory lock -> budget_accounts -> accounts.
     *
     * @param  callable(ResolvedExecutionTarget): void  $reserveCallback
     */
    public function resolveAndReserve(
        TargetSelectionRequest $request,
        callable $reserveCallback,
        ?CarbonImmutable $now = null,
    ): ResolvedExecutionTarget|AllTargetsExhausted {
        $routingSettings = $this->settings->routing();
        $budgetSettings = $this->budgetPolicy->resolve($this->settings);

        // Reactivate expired quota_exhausted accounts OUTSIDE the reservation transaction
        // so accounts row locks are never acquired before budget_accounts locks (prevents AB-BA deadlock).
        $preClock = ($now ?? DatabaseClock::now($this->db()))->utc();
        $this->accounts->reactivateExpiredQuotaExhausted($preClock);

        // Static Phase executes strictly BEFORE opening the locked reservation transaction.
        $staticPlan = $this->prepareStaticPlan($request, $routingSettings);

        /** @var array<string, LlmAccount> $missingBudgetAlerts */
        $missingBudgetAlerts = [];
        /** @var array<string, LlmAccount> $unsupportedCurrencyAlerts */
        $unsupportedCurrencyAlerts = [];

        $result = $this->db()->transaction(function () use ($request, $reserveCallback, $now, $routingSettings, $budgetSettings, $staticPlan, &$missingBudgetAlerts, &$unsupportedCurrencyAlerts): ResolvedExecutionTarget|array {
            $db = $this->db();
            $db->selectOne(
                'SELECT pg_advisory_xact_lock(hashtext(?))',
                [SpendScopeLockKey::globalBudget($this->options->locks)],
            );

            if ($request->spendScopeKey !== null) {
                $db->selectOne(
                    'SELECT pg_advisory_xact_lock(hashtext(?))',
                    [SpendScopeLockKey::for($request->spendScopeKey, $this->options->locks)],
                );
            }

            $clock = ($now ?? DatabaseClock::now($db))->utc();

            $resolved = $this->evaluateLockedPlan(
                request: $request,
                staticPlan: $staticPlan,
                clock: $clock,
                routingSettings: $routingSettings,
                budgetSettings: $budgetSettings,
                lockForReservation: true,
                missingBudgetAlerts: $missingBudgetAlerts,
                unsupportedCurrencyAlerts: $unsupportedCurrencyAlerts,
            );

            if ($resolved instanceof ResolvedExecutionTarget) {
                $reserveCallback($resolved);
            }

            return $resolved;
        });

        $this->emitMissingBudgetAccountAlerts($missingBudgetAlerts);
        $this->emitUnsupportedCurrencyAlerts($unsupportedCurrencyAlerts);

        if ($result instanceof ResolvedExecutionTarget) {
            return $result;
        }

        return $this->failureHandler->handleAllExhausted(
            $request,
            $result['policies'],
            $result['targets'],
            $result['rejections'],
            $result['clock'],
        );
    }

    /**
     * Resolves an explicit (including inactive) candidate LlmRoutingPolicy using full Static + Locked rules.
     */
    public function resolveForCandidatePolicy(
        TargetSelectionRequest $request,
        LlmRoutingPolicy $policy,
        ?CarbonImmutable $now = null,
    ): ResolvedExecutionTarget|AllTargetsExhausted {
        $clock = ($now ?? DatabaseClock::now($this->db()))->utc();
        $this->accounts->reactivateExpiredQuotaExhausted($clock);

        $mismatchReason = LlmRoutingPolicyRepository::policyMismatchReason(
            policy: $policy,
            scopeKey: $request->docType,
            purpose: $request->purposeValue,
            tier: $request->tierValue,
            pageCount: $request->pageCount,
            aliasResolvers: $this->pipeline->aliasResolvers(),
        );

        if ($mismatchReason !== null) {
            return new AllTargetsExhausted(
                nextRetryAt: $clock->addSeconds(self::MAX_RETRY_HORIZON_SECONDS),
                diagnostics: [
                    'candidate_policy_id' => $policy->id,
                    'rejections' => [[
                        'policy_id' => $policy->id,
                        'target_id' => '',
                        'account_id' => '',
                        'reason' => $mismatchReason,
                    ]],
                ],
            );
        }

        $routingSettings = $this->settings->routing();
        $budgetSettings = $this->budgetPolicy->resolve($this->settings);

        $policyTargetsQuery = ExecutionTarget::on($this->options->connection)
            ->with(['account.provider', 'account.quotaSnapshots', 'model'])
            ->where('model_id', $policy->model_id);
        $policyTargetsQuery->getQuery()->orderBy('priority')->orderBy('id');
        /** @var EloquentCollection<int, ExecutionTarget> $policyTargets */
        $policyTargets = $policyTargetsQuery->get();

        /** @var EloquentCollection<int, LlmRoutingPolicy> $policies */
        $policies = new EloquentCollection([$policy]);
        $staticPlan = $this->buildStaticPlanFromLoaded($request, $policies, $policyTargets, $routingSettings);
        $entry = $staticPlan['entries'][0] ?? null;

        /** @var list<array{policy_id: int, target_id: string, account_id: string, reason: string}> $rejections */
        $rejections = $staticPlan['rejections'];
        $eligible = [];

        /** @var array<string, LlmAccount> $missingBudgetAlerts */
        $missingBudgetAlerts = [];
        /** @var array<string, LlmAccount> $unsupportedCurrencyAlerts */
        $unsupportedCurrencyAlerts = [];

        if ($entry !== null) {
            foreach ($entry['targets'] as $targetEntry) {
                $target = $targetEntry['target'];
                $evaluation = $this->evaluateLockedCandidate(
                    request: $request,
                    policy: $policy,
                    target: $target,
                    pluginScore: $targetEntry['pluginScore'],
                    clock: $clock,
                    routingSettings: $routingSettings,
                    budgetSettings: $budgetSettings,
                    missingBudgetAlerts: $missingBudgetAlerts,
                    unsupportedCurrencyAlerts: $unsupportedCurrencyAlerts,
                );

                if (is_string($evaluation)) {
                    $rejections[] = [
                        'policy_id' => $policy->id,
                        'target_id' => $target->id,
                        'account_id' => $target->account_id,
                        'reason' => $evaluation,
                    ];

                    continue;
                }

                $eligible[] = $evaluation;
            }
        }

        $this->emitMissingBudgetAccountAlerts($missingBudgetAlerts);
        $this->emitUnsupportedCurrencyAlerts($unsupportedCurrencyAlerts);

        if ($eligible !== []) {
            usort($eligible, self::compareEligibleTargets(...));

            return $eligible[0];
        }

        return new AllTargetsExhausted(
            nextRetryAt: $this->failureHandler->estimateNextRetryAt($policyTargets, $clock),
            diagnostics: [
                'candidate_policy_id' => $policy->id,
                'rejections' => $rejections,
            ],
        );
    }

    public function confirmLaunch(string $accountLabel, string $modelKey): void
    {
        $this->failureHandler->notifyRecoveryIfNeeded($accountLabel, $modelKey);
    }

    /**
     * @param  array<string, string|list<string>>  $headers
     */
    public function handleProviderFailure(
        LlmAccount $account,
        string $providerCode,
        int $httpStatus,
        string $body,
        array $headers = [],
        ?TargetSelectionRequest $failoverRequest = null,
        ?CarbonImmutable $now = null,
    ): ResolvedExecutionTarget|AllTargetsExhausted|null {
        $clock = ($now ?? DatabaseClock::now($this->db()))->utc();
        $failoverAllowed = $this->failureHandler->applyFailure($account, $providerCode, $httpStatus, $body, $headers, $clock);

        if (! $failoverAllowed || $failoverRequest === null) {
            return null;
        }

        return $this->resolve($failoverRequest->withExcludedAccountId($account->id), $clock);
    }

    public function handleBilledErrorReceipt(VerifiedReceipt $receipt, ?CarbonImmutable $now = null): void
    {
        $this->failureHandler->handleBilledErrorReceipt($receipt, $now);
    }

    /**
     * Executes an attempt callback across ordered failover routes up to configured failover attempts.
     *
     * @param  callable(ResolvedExecutionTarget): mixed  $attemptRunner
     */
    public function resolveWithFailover(
        TargetSelectionRequest $request,
        callable $attemptRunner,
        ?int $maxHops = null,
        ?CarbonImmutable $now = null,
    ): mixed {
        $routingSettings = $this->settings->routing();
        $configuredHops = $this->options->routing->maxFailoverAttempts !== 3
            ? $this->options->routing->maxFailoverAttempts
            : $routingSettings['max_failover_hops'];
        $hops = $maxHops ?? $configuredHops;
        $maxAttempts = max(1, $hops + 1);

        $currentRequest = $request;
        $lastClassification = null;
        $lastResolved = null;
        /** @var array<string, mixed> $lastOutcome */
        $lastOutcome = [];

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $attemptClock = ($now ?? DatabaseClock::now($this->db()))->utc();
            $resolved = $this->resolve($currentRequest, $attemptClock);
            if ($resolved instanceof AllTargetsExhausted) {
                return $resolved;
            }

            $outcome = $attemptRunner($resolved);
            if (! is_array($outcome) || ($outcome['ok'] ?? true) === true) {
                $this->confirmLaunch($resolved->account->label, $resolved->model->model_key);

                return $outcome;
            }

            /** @var array<string, mixed> $normalizedOutcome */
            $normalizedOutcome = [];
            foreach ($outcome as $k => $v) {
                if (is_string($k)) {
                    $normalizedOutcome[$k] = $v;
                }
            }

            $status = is_int($normalizedOutcome['status'] ?? null) ? $normalizedOutcome['status'] : 500;
            $body = is_string($normalizedOutcome['body'] ?? null) ? $normalizedOutcome['body'] : '';
            /** @var array<string, string|list<string>> $rawHeaders */
            $rawHeaders = is_array($normalizedOutcome['headers'] ?? null) ? $normalizedOutcome['headers'] : [];
            $providerCode = is_string($normalizedOutcome['provider'] ?? null)
                ? $normalizedOutcome['provider']
                : $resolved->account->provider->driver;

            $postAttemptClock = ($now ?? DatabaseClock::now($this->db()))->utc();
            $classification = $this->failureHandler->classifyError($providerCode, $status, $body, $rawHeaders, $postAttemptClock);
            $lastClassification = $classification;
            $lastResolved = $resolved;
            $lastOutcome = $normalizedOutcome;

            if (in_array($classification->kind, [ProviderErrorKind::Unknown, ProviderErrorKind::Timeout], true)) {
                return new FailoverExecutionFailure(
                    reason: $classification->kind === ProviderErrorKind::Timeout ? 'timeout_outcome_preserved' : 'unknown_outcome_preserved',
                    classification: $classification,
                    lastTarget: $resolved,
                    lastOutcome: $normalizedOutcome,
                    retryAfterSeconds: $classification->retryAfterSeconds,
                    attemptsExecuted: $attempt,
                    preserveReservation: true,
                );
            }

            if ($classification->kind === ProviderErrorKind::FileProcessing) {
                return new FailoverExecutionFailure(
                    reason: 'file_processing_delay',
                    classification: $classification,
                    lastTarget: $resolved,
                    lastOutcome: $normalizedOutcome,
                    retryAfterSeconds: $classification->retryAfterSeconds ?? 3,
                    attemptsExecuted: $attempt,
                );
            }

            if ($classification->kind === ProviderErrorKind::ContextLengthExceeded) {
                return new FailoverExecutionFailure(
                    reason: 'split_required',
                    classification: $classification,
                    lastTarget: $resolved,
                    lastOutcome: $normalizedOutcome,
                    retryAfterSeconds: null,
                    attemptsExecuted: $attempt,
                );
            }

            if ($classification->kind === ProviderErrorKind::ClientRejected) {
                return new FailoverExecutionFailure(
                    reason: 'client_rejected',
                    classification: $classification,
                    lastTarget: $resolved,
                    lastOutcome: $normalizedOutcome,
                    retryAfterSeconds: null,
                    attemptsExecuted: $attempt,
                );
            }

            $failoverAllowed = $this->failureHandler->applyFailure(
                account: $resolved->account,
                providerCode: $providerCode,
                httpStatus: $status,
                body: $body,
                headers: $rawHeaders,
                clock: $postAttemptClock,
            );

            if (! $failoverAllowed) {
                return new FailoverExecutionFailure(
                    reason: 'failover_disallowed',
                    classification: $classification,
                    lastTarget: $resolved,
                    lastOutcome: $normalizedOutcome,
                    retryAfterSeconds: $classification->retryAfterSeconds,
                    attemptsExecuted: $attempt,
                );
            }

            $currentRequest = $currentRequest
                ->withExcludedAccountId($resolved->account->id)
                ->withExcludedTargetId($resolved->target->id);
        }

        return new FailoverExecutionFailure(
            reason: 'max_failover_hops_reached',
            classification: $lastClassification,
            lastTarget: $lastResolved,
            lastOutcome: $lastOutcome,
            retryAfterSeconds: $lastClassification?->retryAfterSeconds,
            attemptsExecuted: $maxAttempts,
        );
    }

    public static function toPinnedContext(
        ResolvedExecutionTarget $resolved,
        string $routePolicyVersion = 'smart/1',
        ?ProviderDriverRegistry $drivers = null,
    ): PinnedLlmContext {
        return PricingSnapshotFactory::toPinnedContext(
            resolved: $resolved,
            routePolicyVersion: $routePolicyVersion,
            drivers: $drivers,
        );
    }

    /**
     * @param  array<string, string|list<string>>  $headers
     */
    public function classifyProviderError(
        string $providerCode,
        int $httpStatus,
        string $body,
        array $headers = [],
        ?CarbonImmutable $now = null,
    ): ProviderErrorClassification {
        return $this->failureHandler->classifyError($providerCode, $httpStatus, $body, $headers, ($now ?? CarbonImmutable::now('UTC'))->utc());
    }

    /**
     * @param  array<string, mixed>  $routingSettings
     * @return array{
     *     entries: list<array{policy: LlmRoutingPolicy, targets: list<array{target: ExecutionTarget, pluginScore: int}>, subscriptionBoost: int, modeBoost: int, maxPluginScore: int, originalIndex: int}>,
     *     modelIds: list<int>,
     *     allTargets: EloquentCollection<int, ExecutionTarget>,
     *     rejections: list<array{policy_id: int, target_id: string, account_id: string, reason: string}>
     * }
     */
    private function prepareStaticPlan(TargetSelectionRequest $request, array $routingSettings): array
    {
        $rawPolicies = $this->policies->candidatesFor(
            scopeKey: $request->docType,
            purpose: $request->purposeValue,
            tier: $request->tierValue,
            pageCount: $request->pageCount,
        );

        /** @var list<int> $modelIds */
        $modelIds = $rawPolicies->pluck('model_id')->unique()->values()->all();

        if ($modelIds === []) {
            /** @var EloquentCollection<int, ExecutionTarget> $allTargets */
            $allTargets = new EloquentCollection;
        } else {
            $allTargetsQuery = ExecutionTarget::on($this->options->connection)
                ->with(['account.provider', 'account.quotaSnapshots', 'model']);
            $allTargetsQuery->getQuery()->whereIn('model_id', $modelIds)->orderBy('priority')->orderBy('id');
            /** @var EloquentCollection<int, ExecutionTarget> $allTargets */
            $allTargets = $allTargetsQuery->get();
        }

        return $this->buildStaticPlanFromLoaded($request, $rawPolicies, $allTargets, $routingSettings);
    }

    /**
     * @param  EloquentCollection<int, LlmRoutingPolicy>  $policies
     * @param  EloquentCollection<int, ExecutionTarget>  $allTargets
     * @param  array<string, mixed>  $routingSettings
     * @return array{
     *     entries: list<array{policy: LlmRoutingPolicy, targets: list<array{target: ExecutionTarget, pluginScore: int}>, subscriptionBoost: int, modeBoost: int, maxPluginScore: int, originalIndex: int}>,
     *     modelIds: list<int>,
     *     allTargets: EloquentCollection<int, ExecutionTarget>,
     *     rejections: list<array{policy_id: int, target_id: string, account_id: string, reason: string}>
     * }
     */
    private function buildStaticPlanFromLoaded(
        TargetSelectionRequest $request,
        EloquentCollection $policies,
        EloquentCollection $allTargets,
        array $routingSettings,
    ): array {
        $canonicalPurpose = $this->pipeline->canonicalPurpose($request->purposeValue, PurposeAliasContext::TargetSelection);
        $hasNonApiCandidates = $allTargets->contains(
            static fn (ExecutionTarget $target): bool => $target->account?->billing_mode === 'subscription_quota',
        );
        $preferSubscription = $hasNonApiCandidates
            && (($routingSettings['prefer_subscription_quota_over_api'] ?? true) === true)
            && (($routingSettings['external_gateway_enabled'] ?? true) === true);
        $allowPaidFallback = (bool) ($routingSettings['allow_paid_api_fallback'] ?? true);
        $openaiMaxPromptTokens = is_int($routingSettings['openai_max_prompt_tokens'] ?? null)
            ? $routingSettings['openai_max_prompt_tokens']
            : 240_000;

        $excludedTargetIds = $request->excludedTargetIds;
        if ($request->excludedAccountIds !== []) {
            foreach ($allTargets as $candidateTarget) {
                if (in_array($candidateTarget->account_id, $request->excludedAccountIds, true)) {
                    $excludedTargetIds[] = $candidateTarget->id;
                }
            }
            $excludedTargetIds = array_values(array_unique($excludedTargetIds));
        }

        $targetsByModel = $allTargets->groupBy('model_id');
        /** @var list<array{policy_id: int, target_id: string, account_id: string, reason: string}> $rejections */
        $rejections = [];
        $entries = [];

        foreach ($policies->values() as $originalIndex => $policy) {
            /** @var EloquentCollection<int, ExecutionTarget> $policyTargets */
            $policyTargets = $targetsByModel->get($policy->model_id, new EloquentCollection);
            $staticEligibleTargets = [];
            $maxPluginScore = PHP_INT_MIN;

            $baseAttributes = [
                'estimated_output_tokens' => $request->estimatedOutputTokens,
                'openai_max_prompt_tokens' => $openaiMaxPromptTokens,
                'has_non_api_fallback_context' => $request->hasNonApiStepsInPlan || $hasNonApiCandidates,
                'input_mode' => $policy->input_mode,
                'preferred_execution_via' => $policy->preferred_execution_via ?? '',
                'policy_priority' => $policy->priority,
                'is_background_run' => $request->isBackgroundRun,
                'external_gateway_enabled' => (bool) ($routingSettings['external_gateway_enabled'] ?? true),
            ];
            if (is_int($routingSettings['gemini_whole_pdf_min_pages'] ?? null)) {
                $baseAttributes['gemini_whole_pdf_min_pages'] = $routingSettings['gemini_whole_pdf_min_pages'];
            }

            $routingContext = new RoutingContext(
                canonicalPurpose: $canonicalPurpose,
                complexityTier: $request->tierValue,
                scopeKey: $request->docType,
                spendScopeKey: $request->spendScopeKey,
                pageCount: $request->pageCount,
                scannedPdf: $request->isScanned,
                expectedPrefixReuses: $request->expectedPrefixReuses,
                promptTokens: $request->estimatedInputTokens,
                requiresRawPdfVision: $request->requiresRawPdfVision,
                allowPaidApiFallback: $allowPaidFallback,
                excludedTargetIds: $excludedTargetIds,
                attributes: $baseAttributes,
            );

            foreach ($policyTargets as $target) {
                $account = $target->account;
                $model = $target->model;
                if ($account === null || $model === null) {
                    $rejections[] = [
                        'policy_id' => $policy->id,
                        'target_id' => $target->id,
                        'account_id' => $target->account_id,
                        'reason' => 'missing_relation',
                    ];

                    continue;
                }

                if (LlmModel::isBannedModelKey($model->model_key) || LlmModel::isBannedModelKey($target->remote_model_id)) {
                    $rejections[] = [
                        'policy_id' => $policy->id,
                        'target_id' => $target->id,
                        'account_id' => $target->account_id,
                        'reason' => 'banned_model',
                    ];

                    continue;
                }

                $candidate = $this->toTargetCandidate($target, $account, $model);
                $verdict = $this->pipeline->evaluateEligibility($candidate, $routingContext);
                if (! $verdict->allowed) {
                    $rejections[] = [
                        'policy_id' => $policy->id,
                        'target_id' => $target->id,
                        'account_id' => $target->account_id,
                        'reason' => $verdict->reasonCode ?? 'rule_denied',
                    ];

                    continue;
                }

                $pluginScore = $this->pipeline->score($candidate, $routingContext);
                if ($pluginScore > $maxPluginScore) {
                    $maxPluginScore = $pluginScore;
                }

                $staticEligibleTargets[] = [
                    'target' => $target,
                    'pluginScore' => $pluginScore,
                ];
            }

            $subscriptionBoost = $preferSubscription
                ? ($policy->preferred_execution_via !== null && $policy->preferred_execution_via !== 'direct_api' ? 0 : 1)
                : 0;

            $modeBoost = 0;
            if ($request->preferredMode !== null) {
                $modeBoost = $policy->input_mode === $request->preferredMode ? 0 : 1;
            } elseif ($canonicalPurpose === 'attached_document_dialogue') {
                $modeBoost = $policy->input_mode === 'attached_document_dialogue' ? 0 : 1;
            }

            $entries[] = [
                'policy' => $policy,
                'targets' => $staticEligibleTargets,
                'subscriptionBoost' => $subscriptionBoost,
                'modeBoost' => $modeBoost,
                'maxPluginScore' => $maxPluginScore === PHP_INT_MIN ? 0 : $maxPluginScore,
                'originalIndex' => $originalIndex,
            ];
        }

        usort($entries, static function (array $left, array $right): int {
            $highScoreCmp = intdiv($right['maxPluginScore'], 1000) <=> intdiv($left['maxPluginScore'], 1000);
            if ($highScoreCmp !== 0) {
                return $highScoreCmp;
            }

            $subCmp = $left['subscriptionBoost'] <=> $right['subscriptionBoost'];
            if ($subCmp !== 0) {
                return $subCmp;
            }

            $modeCmp = $left['modeBoost'] <=> $right['modeBoost'];
            if ($modeCmp !== 0) {
                return $modeCmp;
            }

            $scoreCmp = $right['maxPluginScore'] <=> $left['maxPluginScore'];
            if ($scoreCmp !== 0) {
                return $scoreCmp;
            }

            return $left['originalIndex'] <=> $right['originalIndex'];
        });

        /** @var list<int> $modelIds */
        $modelIds = $policies->pluck('model_id')->unique()->values()->all();

        return [
            'entries' => $entries,
            'modelIds' => $modelIds,
            'allTargets' => $allTargets,
            'rejections' => $rejections,
        ];
    }

    /**
     * @param  array{
     *     entries: list<array{policy: LlmRoutingPolicy, targets: list<array{target: ExecutionTarget, pluginScore: int}>, subscriptionBoost: int, modeBoost: int, maxPluginScore: int, originalIndex: int}>,
     *     modelIds: list<int>,
     *     allTargets: EloquentCollection<int, ExecutionTarget>,
     *     rejections: list<array{policy_id: int, target_id: string, account_id: string, reason: string}>
     * }  $staticPlan
     * @param  array<string, mixed>  $routingSettings
     * @param  array<string, mixed>  $budgetSettings
     * @param  array<string, LlmAccount>  $missingBudgetAlerts
     * @param  array<string, LlmAccount>  $unsupportedCurrencyAlerts
     * @return ResolvedExecutionTarget|array{
     *     policies: EloquentCollection<int, LlmRoutingPolicy>,
     *     targets: EloquentCollection<int, ExecutionTarget>,
     *     rejections: list<array{policy_id: int, target_id: string, account_id: string, reason: string}>,
     *     clock: CarbonImmutable
     * }
     */
    private function evaluateLockedPlan(
        TargetSelectionRequest $request,
        array $staticPlan,
        CarbonImmutable $clock,
        array $routingSettings,
        array $budgetSettings,
        bool $lockForReservation,
        array &$missingBudgetAlerts = [],
        array &$unsupportedCurrencyAlerts = [],
    ): ResolvedExecutionTarget|array {
        $db = $this->db();
        $modelIds = $staticPlan['modelIds'];

        /** @var array<string, ExecutionTarget> $freshTargetsById */
        $freshTargetsById = [];
        /** @var array<string, true> $lockedBudgetAccountIds */
        $lockedBudgetAccountIds = [];

        if ($lockForReservation && $modelIds !== []) {
            $accountQuery = ExecutionTarget::on($this->options->connection);
            $accountQuery->getQuery()->whereIn('model_id', $modelIds)->distinct()->orderBy('account_id');
            /** @var list<string> $accountIdsToLock */
            $accountIdsToLock = $accountQuery->pluck('account_id')->all();

            if ($accountIdsToLock !== []) {
                $budgetQuery = LlmAccount::on($this->options->connection);
                $budgetQuery->getQuery()->whereIn('id', $accountIdsToLock)->distinct()->orderBy('budget_account_id');
                /** @var list<string> $budgetAccountIds */
                $budgetAccountIds = $budgetQuery->pluck('budget_account_id')->all();

                if ($budgetAccountIds !== []) {
                    $budgetAccountsTable = SchemaTables::table('budget_accounts', $db);
                    $placeholders = implode(',', array_fill(0, count($budgetAccountIds), '?'));
                    $budgetRows = $db->select(
                        "SELECT account_id, currency FROM {$budgetAccountsTable} WHERE account_id IN ({$placeholders}) ORDER BY account_id, currency FOR UPDATE",
                        $budgetAccountIds,
                    );
                    foreach ($budgetRows as $budgetRow) {
                        if (is_object($budgetRow) && is_string($budgetRow->account_id ?? null)) {
                            $lockedBudgetAccountIds[$budgetRow->account_id] = true;
                        }
                    }
                }

                $lockAccountsQuery = LlmAccount::on($this->options->connection);
                $lockAccountsQuery->getQuery()->whereIn('id', $accountIdsToLock)->orderBy('id')->lockForUpdate();
                $lockAccountsQuery->get();
            }

            $freshTargetsQuery = ExecutionTarget::on($this->options->connection)
                ->with(['account.provider', 'account.quotaSnapshots', 'model']);
            $freshTargetsQuery->getQuery()->whereIn('model_id', $modelIds)->orderBy('priority')->orderBy('id');
            $freshTargets = $freshTargetsQuery->get();

            foreach ($freshTargets as $freshTarget) {
                $freshTargetsById[$freshTarget->id] = $freshTarget;
            }
        }

        /** @var list<array{policy_id: int, target_id: string, account_id: string, reason: string}> $rejections */
        $rejections = $staticPlan['rejections'];
        $orderedPolicies = new EloquentCollection(
            array_map(static fn (array $entry): LlmRoutingPolicy => $entry['policy'], $staticPlan['entries']),
        );

        foreach ($staticPlan['entries'] as $entry) {
            $policy = $entry['policy'];
            $eligible = [];

            foreach ($entry['targets'] as $targetEntry) {
                $target = $freshTargetsById[$targetEntry['target']->id] ?? $targetEntry['target'];
                $budgetAccountId = $target->account?->budget_account_id;
                $hasBudgetAccount = $lockForReservation
                    ? ($budgetAccountId !== null && isset($lockedBudgetAccountIds[$budgetAccountId]))
                    : null;

                $evaluation = $this->evaluateLockedCandidate(
                    request: $request,
                    policy: $policy,
                    target: $target,
                    pluginScore: $targetEntry['pluginScore'],
                    clock: $clock,
                    routingSettings: $routingSettings,
                    budgetSettings: $budgetSettings,
                    hasBudgetAccount: $hasBudgetAccount,
                    missingBudgetAlerts: $missingBudgetAlerts,
                    unsupportedCurrencyAlerts: $unsupportedCurrencyAlerts,
                );

                if (is_string($evaluation)) {
                    $rejections[] = [
                        'policy_id' => $policy->id,
                        'target_id' => $target->id,
                        'account_id' => $target->account_id,
                        'reason' => $evaluation,
                    ];

                    continue;
                }

                $eligible[] = $evaluation;
            }

            if ($eligible !== []) {
                usort($eligible, self::compareEligibleTargets(...));

                return $eligible[0];
            }
        }

        $targetsForRetry = $freshTargetsById !== []
            ? new EloquentCollection(array_values($freshTargetsById))
            : $staticPlan['allTargets'];

        return [
            'policies' => $orderedPolicies,
            'targets' => $targetsForRetry,
            'rejections' => $rejections,
            'clock' => $clock,
        ];
    }

    /**
     * @param  array<string, mixed>  $routingSettings
     * @param  array<string, mixed>  $budgetSettings
     * @param  array<string, LlmAccount>  $missingBudgetAlerts
     * @param  array<string, LlmAccount>  $unsupportedCurrencyAlerts
     */
    private function evaluateLockedCandidate(
        TargetSelectionRequest $request,
        LlmRoutingPolicy $policy,
        ExecutionTarget $target,
        int $pluginScore,
        CarbonImmutable $clock,
        array $routingSettings,
        array $budgetSettings,
        ?bool $hasBudgetAccount = null,
        array &$missingBudgetAlerts = [],
        array &$unsupportedCurrencyAlerts = [],
    ): ResolvedExecutionTarget|string {
        $account = $target->account;
        $model = $target->model;

        if ($account === null || $model === null) {
            return 'missing_relation';
        }

        if (! $account->provider->is_active) {
            return 'provider_inactive';
        }

        if (! $model->is_active) {
            return 'model_inactive';
        }

        if (LlmModel::isBannedModelKey($model->model_key) || LlmModel::isBannedModelKey($target->remote_model_id)) {
            return 'banned_model';
        }

        if ($model->eol_date !== null && $model->eol_date->lte($clock->startOfDay())) {
            return 'model_eol';
        }

        if (! $account->locally_enabled) {
            return 'account_disabled';
        }

        if (! $account->is_available_remote) {
            return 'account_unavailable_remote';
        }

        if ($account->billing_tier === LlmAccount::BANNED_BILLING_TIER
            || $account->billing_tier === 'unknown_unverified'
            || ! in_array($account->billing_tier, [...LlmAccount::VERIFIED_PAID_TIERS, ...LlmAccount::VERIFIED_SUBSCRIPTION_TIERS], true)
            || ($target->effectiveCapabilities()['allows_free_tier_commercial'] ?? false) === true) {
            return 'banned_billing_tier';
        }

        if (! $target->locally_enabled) {
            return 'target_disabled';
        }

        if (! $target->is_available_remote) {
            return 'target_unavailable_remote';
        }

        if (in_array($target->availability, ExecutionTarget::UNAVAILABLE_FOR_NEW_RUNS, true)) {
            return 'target_unavailable:'.$target->availability;
        }

        $isExternalGateway = $account->execution_via !== 'direct_api';
        if ($isExternalGateway && ($routingSettings['external_gateway_enabled'] ?? true) !== true) {
            return 'external_gateway_disabled';
        }

        if (in_array($account->id, $request->excludedAccountIds, true)) {
            return 'excluded_account';
        }

        if ($account->status !== 'active') {
            return 'account_status:'.$account->status;
        }

        if ($account->billing_group_id !== null
            && $account->billing_group_id !== ''
            && ($budgetSettings['gemini_prepay_auto_pause_on_402'] ?? true) === true) {
            $groupPausedQuery = LlmAccount::on($this->options->connection)
                ->where('billing_group_id', $account->billing_group_id)
                ->where('status', 'balance_exhausted');
            $groupPausedQuery->getQuery()
                ->whereIn('status_reason', [GeminiAssetReceiptPolicy::PREPAY_402_CODE, 'balance_exhausted_guard'])
                ->whereRaw("COALESCE(billing_sync_config->'holds'->'balance_hold'->>'scope', '') <> 'single_account'");
            if ($groupPausedQuery->getQuery()->exists()) {
                return 'billing_group_balance_exhausted';
            }
        }

        if ($account->cooldown_until !== null && $account->cooldown_until->gt($clock)) {
            return 'account_cooldown';
        }

        if ($target->availability === 'cooldown' && ($target->cooldown_until === null || $target->cooldown_until->gt($clock))) {
            return 'target_cooldown';
        }

        if ($target->cooldown_until !== null && $target->cooldown_until->gt($clock)) {
            return 'target_cooldown';
        }

        if ($policy->preferred_execution_via !== null && $account->execution_via !== $policy->preferred_execution_via) {
            return 'execution_via_mismatch';
        }

        if ($policy->pinned_account_id !== null && $account->id !== $policy->pinned_account_id) {
            return 'pinned_account_mismatch';
        }

        $capabilities = $target->effectiveCapabilities();

        if ($request->requiresRawPdfVision && ($capabilities['raw_pdf_vision'] ?? false) !== true) {
            return 'missing_raw_pdf_vision';
        }

        if ($policy->input_mode === 'attached_document_dialogue' && ($capabilities['supports_attachments'] ?? false) !== true) {
            return 'missing_supports_attachments';
        }

        $externalDriver = $this->drivers?->findExternalDriver($account->provider->driver);
        if (($externalDriver !== null && ! $externalDriver->supportsPolicyMaxOutputTokens() && $policy->max_output_tokens !== null)
            || ($account->provider->transport_kind !== 'direct_api' && $externalDriver === null && $policy->max_output_tokens !== null)) {
            return 'max_output_tokens_unsupported_on_provider';
        }

        $resolvedEffort = $this->pricingFactory->resolveAllowedEffort($model, $target, $policy, $account->provider->driver);
        if ($resolvedEffort === false) {
            return 'effort_not_allowed';
        }

        /** @var LlmAccountQuotaSnapshot|null $snapshot */
        $snapshot = $account->quotaSnapshots->firstWhere('quota_group', $target->quota_group);
        $quotaDenial = $this->quotaCheck->denyReason($account, $snapshot, $clock, $routingSettings);
        if ($quotaDenial !== null) {
            return $quotaDenial;
        }

        try {
            [$pricing, $plannedCacheTtl, $serviceTier] = $this->pricingFactory->build(
                request: $request,
                policy: $policy,
                target: $target,
                account: $account,
                model: $model,
                capabilities: $capabilities,
                routingSettings: $routingSettings,
                budgetSettings: $budgetSettings,
                clock: $clock,
                resolvedEffort: $resolvedEffort,
            );
            $upperBoundMicros = CostMath::upperBoundMicros($pricing, $plannedCacheTtl);
        } catch (InvalidArgumentException|OverflowException) {
            return 'invalid_provider_pricing';
        }

        $spendDenial = $this->spendCheck->denyReason(
            request: $request,
            policy: $policy,
            account: $account,
            upperBoundMicros: $upperBoundMicros,
            clock: $clock,
            budgetSettings: $budgetSettings,
            hasBudgetAccount: $hasBudgetAccount,
            currency: $pricing->currency,
        );
        if ($spendDenial !== null) {
            if ($spendDenial === 'budget_account_missing') {
                $missingBudgetAlerts[$account->id] = $account;
            } elseif ($spendDenial === 'unsupported_currency_conversion') {
                $unsupportedCurrencyAlerts[$account->id] = $account;
            }

            return $spendDenial;
        }

        $score = $this->scoreCandidate($account, $target, $snapshot, $routingSettings) + (float) $pluginScore;

        return new ResolvedExecutionTarget(
            account: $account,
            model: $model,
            target: $target,
            policy: $policy,
            pricing: $pricing,
            inputMode: $policy->input_mode,
            plannedCacheTtl: $plannedCacheTtl,
            resolvedEffort: $resolvedEffort,
            score: $score,
            serviceTier: $serviceTier,
            expectedPrefixReuses: max(1, $request->expectedPrefixReuses),
            apiSurface: $model->vendor === 'gemini'
                ? ($policy->input_mode === 'whole_pdf_interactions' ? 'interactions' : 'generate_content')
                : null,
        );
    }

    private function toTargetCandidate(ExecutionTarget $target, LlmAccount $account, LlmModel $model): TargetCandidate
    {
        $capabilities = [];
        foreach ($target->effectiveCapabilities() as $key => $value) {
            if ($value === true && $key !== '') {
                $capabilities[] = $key;
            }
        }
        $capabilities[] = 'execution_via:'.$account->execution_via;
        $capabilities[] = 'vendor:'.$model->vendor;

        return new TargetCandidate(
            targetId: $target->id,
            accountId: $account->id,
            providerKey: $account->provider->driver,
            modelKey: $model->model_key,
            billingTier: $account->billing_tier,
            billingMode: $account->billing_mode,
            effectiveContextTokens: $target->effectiveContextWindow(),
            capabilities: array_values(array_unique($capabilities)),
            priority: $target->priority,
            isActive: $model->is_active && $account->provider->is_active,
            locallyEnabled: $target->locally_enabled && $account->locally_enabled,
            isAvailableRemote: $target->is_available_remote && $account->is_available_remote,
            availability: $target->availability,
        );
    }

    private static function compareEligibleTargets(ResolvedExecutionTarget $left, ResolvedExecutionTarget $right): int
    {
        $scoreCmp = $right->score <=> $left->score;
        if ($scoreCmp !== 0) {
            return $scoreCmp;
        }

        $priorityCmp = $left->target->priority <=> $right->target->priority;
        if ($priorityCmp !== 0) {
            return $priorityCmp;
        }

        $accountCmp = strcmp($left->account->id, $right->account->id);
        if ($accountCmp !== 0) {
            return $accountCmp;
        }

        return strcmp($left->target->id, $right->target->id);
    }

    /**
     * @param  array<string, mixed>  $routingSettings
     */
    private function scoreCandidate(
        LlmAccount $account,
        ExecutionTarget $target,
        ?LlmAccountQuotaSnapshot $snapshot,
        array $routingSettings,
    ): float {
        $score = $account->active_inflight < $account->max_concurrency ? 100.0 : 0.0;

        if ($account->billing_mode === 'subscription_quota') {
            $used7d = $snapshot !== null && $snapshot->window_7d_used_fraction !== null ? $snapshot->window_7d_used_fraction : 0.50;
            $used5h = $snapshot !== null && $snapshot->window_5h_used_fraction !== null ? $snapshot->window_5h_used_fraction : 0.50;
            $score += 10.0 * (0.65 * (1.0 - $used7d) + 0.35 * (1.0 - $used5h));
            if (($routingSettings['prefer_subscription_quota_over_api'] ?? true) === true) {
                $score += 20.0;
            }
        } else {
            $score += (float) (100 - $target->priority);
        }

        return $score;
    }

    /**
     * @param  array<string, LlmAccount>  $missingBudgetAlerts
     */
    private function emitMissingBudgetAccountAlerts(array $missingBudgetAlerts): void
    {
        foreach ($missingBudgetAlerts as $account) {
            $this->alerts?->notifySpendGuardPaused(
                dedupKey: 'budget_account_missing:'.$account->id,
                title: "Account {$account->label} missing budget_accounts policy row",
                details: sprintf(
                    'Metered API account %s (%s) was excluded fail-closed because budget_accounts row "%s" does not exist.',
                    $account->label,
                    $account->id,
                    $account->budget_account_id,
                ),
            );
        }
    }

    /**
     * @param  array<string, LlmAccount>  $unsupportedCurrencyAlerts
     */
    private function emitUnsupportedCurrencyAlerts(array $unsupportedCurrencyAlerts): void
    {
        foreach ($unsupportedCurrencyAlerts as $account) {
            $this->alerts?->notifySpendGuardPaused(
                dedupKey: 'unsupported_currency_conversion:'.$account->id,
                title: "Account {$account->label} blocked by unconvertible currency",
                details: sprintf(
                    'Metered API account %s (%s) was excluded fail-closed because USD spend limits cannot be verified with unconvertible currency balances.',
                    $account->label,
                    $account->id,
                ),
            );
        }
    }

    private function db(): Connection
    {
        return DB::connection($this->options->connection);
    }
}
