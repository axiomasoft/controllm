<?php

declare(strict_types=1);

namespace ControLlm\Core\Tests\Integration;

use Carbon\CarbonImmutable;
use ControLlm\Application\Actions\ActivateLlmAccountAction;
use ControLlm\Application\Execution\ProviderOperationPlan;
use ControLlm\Application\Execution\ProviderWireRequest;
use ControLlm\Application\Routing\PricingSnapshotFactory;
use ControLlm\Application\Routing\RoutingRulePipeline;
use ControLlm\Application\Routing\SmartTargetResolver;
use ControLlm\Configuration\ControLlmOptions;
use ControLlm\Configuration\LocksOptions;
use ControLlm\Configuration\RoutingOptions;
use ControLlm\Configuration\WireOptions;
use ControLlm\Contracts\Async\AsyncOperationWake;
use ControLlm\Contracts\Events\LlmAlertNotifier;
use ControLlm\Contracts\Execution\RetryEligibilityPolicy;
use ControLlm\Contracts\Routing\TargetEligibilityRule;
use ControLlm\Contracts\Security\CredentialResolver;
use ControLlm\Contracts\Settings\RoutingSettingsProvider;
use ControLlm\Core\Tests\Support\PgCatalogTestCase;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\PricingSnapshot;
use ControLlm\Domain\Dto\Requests\ReceiptAssessment;
use ControLlm\Domain\Dto\Requests\RequestIdentity;
use ControLlm\Domain\Dto\Requests\VerifiedReceipt;
use ControLlm\Domain\Dto\Routing\AllTargetsExhausted;
use ControLlm\Domain\Dto\Routing\FailoverExecutionFailure;
use ControLlm\Domain\Dto\Routing\ResolvedExecutionTarget;
use ControLlm\Domain\Dto\Routing\RetryCandidate;
use ControLlm\Domain\Dto\Routing\RetryDecision;
use ControLlm\Domain\Dto\Routing\RoutingContext;
use ControLlm\Domain\Dto\Routing\RuleVerdict;
use ControLlm\Domain\Dto\Routing\TargetCandidate;
use ControLlm\Domain\Dto\Routing\TargetSelectionRequest;
use ControLlm\Domain\Enums\AsyncOperationStatus;
use ControLlm\Domain\Enums\AuthHeaderScheme;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Domain\Enums\ReceiptOutcome;
use ControLlm\Errors\OperationDenied;
use ControLlm\Infrastructure\Eloquent\ExecutionTarget;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use ControLlm\Infrastructure\Eloquent\LlmAccountQuotaSnapshot;
use ControLlm\Infrastructure\Eloquent\LlmModel;
use ControLlm\Infrastructure\Eloquent\LlmRoutingPolicy;
use ControLlm\Infrastructure\Eloquent\Provider;
use ControLlm\Infrastructure\Repositories\Async\AsyncOperationRepository;
use ControLlm\Infrastructure\Repositories\Catalog\ExecutionTargetRepository;
use ControLlm\Infrastructure\Repositories\Request\FinancialReservationRepository;
use ControLlm\Infrastructure\Transport\DirectHttpTransport;
use ControLlm\Infrastructure\Transport\DirectSendGate;
use ControLlm\Infrastructure\Transport\ProviderEndpointPolicy;
use Illuminate\Database\Connection;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Str;
use Packman\Plugins\Contracts\Contributions\Extensions;

uses(PgCatalogTestCase::class);

function seedRoutingGraph(PgCatalogTestCase $test, string $driver = 'openai', bool $seedBudgetAccounts = true): array
{
    $provider = Provider::on('pgsql')->firstOrCreate(
        ['code' => $driver],
        [
            'driver' => $driver,
            'transport_kind' => 'direct_api',
            'base_url' => $driver === 'gemini' ? 'https://generativelanguage.googleapis.com' : 'https://api.openai.com',
            'connection_config' => ['api_version' => 'v1'],
            'is_active' => true,
        ],
    );

    $model = LlmModel::on('pgsql')->create([
        'model_key' => $driver.'-pg-model-'.bin2hex(random_bytes(3)),
        'vendor' => $driver,
        'display_name' => ucfirst($driver).' PG Model',
        'complexity_tier' => 'medium',
        'context_window_tokens' => 200_000,
        'max_output_tokens' => 16_000,
        'allowed_efforts' => ['none', 'low'],
        'default_effort' => 'none',
        'capabilities' => [
            'wire_protocol' => $driver === 'gemini' ? 'generate_content' : 'responses',
            'supports_attachments' => true,
            'raw_pdf_vision' => true,
        ],
        'pricing' => [
            'schema_version' => 2,
            'currency' => 'USD',
            'input_per_1m' => 1_000_000,
            'output_per_1m' => 4_000_000,
            'thinking_per_1m' => 4_000_000,
            'thinking_included_in_output' => true,
        ],
        'is_active' => true,
        'sort_order' => 10,
    ]);

    $acc1 = LlmAccount::on('pgsql')->create([
        'provider_id' => $provider->id,
        'execution_via' => 'direct_api',
        'label' => $driver.'-acc-1-'.bin2hex(random_bytes(2)),
        'credential_key' => 'test_direct_key',
        'budget_account_id' => 'budget-'.$driver.'-1',
        'billing_group_id' => $driver === 'gemini' ? 'gem-group-1' : null,
        'billing_mode' => 'metered_api',
        'billing_tier' => 'paid_standard',
        'status' => 'active',
        'is_available_remote' => true,
        'locally_enabled' => true,
    ]);

    $acc2 = LlmAccount::on('pgsql')->create([
        'provider_id' => $provider->id,
        'execution_via' => 'direct_api',
        'label' => $driver.'-acc-2-'.bin2hex(random_bytes(2)),
        'credential_key' => 'test_direct_key',
        'budget_account_id' => 'budget-'.$driver.'-2',
        'billing_group_id' => $driver === 'gemini' ? 'gem-group-1' : null,
        'billing_mode' => 'metered_api',
        'billing_tier' => 'paid_standard',
        'status' => 'active',
        'is_available_remote' => true,
        'locally_enabled' => true,
    ]);

    if ($seedBudgetAccounts) {
        /** @var FinancialReservationRepository $finance */
        $finance = app(FinancialReservationRepository::class);
        $finance->configureAccount($acc1->budget_account_id, 'USD', 2, '100.00000000', 'seed', 'routing graph seed');
        $finance->configureAccount($acc2->budget_account_id, 'USD', 2, '100.00000000', 'seed', 'routing graph seed');
    }

    $target1 = ExecutionTarget::on('pgsql')->create([
        'id' => (string) Str::uuid(),
        'account_id' => $acc1->id,
        'model_id' => $model->id,
        'remote_model_id' => $model->model_key,
        'quota_group' => 'default',
        'allowed_efforts' => ['none', 'low'],
        'default_effort' => 'none',
        'availability' => 'ready',
        'priority' => 10,
        'is_available_remote' => true,
        'locally_enabled' => true,
    ]);

    $target2 = ExecutionTarget::on('pgsql')->create([
        'id' => (string) Str::uuid(),
        'account_id' => $acc2->id,
        'model_id' => $model->id,
        'remote_model_id' => $model->model_key,
        'quota_group' => 'default',
        'allowed_efforts' => ['none', 'low'],
        'default_effort' => 'none',
        'availability' => 'ready',
        'priority' => 20,
        'is_available_remote' => true,
        'locally_enabled' => true,
    ]);

    $policy = LlmRoutingPolicy::on('pgsql')->create([
        'scope_key' => 'default',
        'purpose' => 'extraction',
        'complexity_tier' => 'medium',
        'priority' => 1,
        'model_id' => $model->id,
        'input_mode' => 'text',
        'service_tier' => 'standard',
        'effort' => 'none',
        'criteria' => ['min_pages' => 1, 'max_pages' => 100],
        'is_active' => true,
    ]);

    return [$provider, $model, $acc1, $acc2, $target1, $target2, $policy];
}

it('enforces I-1 zero pg_locks advisory locks during sendOnce and runs Static rules before DB locks', function (): void {
    [, , $acc1] = seedRoutingGraph($this, 'openai');
    $finance = $this->financeRepo();
    $requests = $this->requestRepo();
    $periodId = $finance->openPeriod($acc1->budget_account_id, 'USD', '2026-01-01T00:00:00+00:00', '2030-01-01T00:00:00+00:00', '100.00000000');

    $staticRuleObserved = ['txLevel' => null, 'advisoryCount' => null];
    $staticRule = new class($this->db, $staticRuleObserved) implements TargetEligibilityRule
    {
        /** @param array<string, mixed> $observed */
        public function __construct(private readonly Connection $db, private array &$observed) {}

        public function key(): string
        {
            return 'test_static_observer';
        }

        public function evaluate(TargetCandidate $candidate, RoutingContext $context): RuleVerdict
        {
            $this->observed['txLevel'] = $this->db->transactionLevel();
            $this->observed['advisoryCount'] = (int) $this->db->selectOne(
                "SELECT count(*)::int AS cnt FROM pg_locks WHERE locktype = 'advisory' AND pid = pg_backend_pid()",
            )->cnt;

            return RuleVerdict::allow();
        }
    };

    $pipeline = new RoutingRulePipeline(
        routingOptions: new RoutingOptions,
        hostEligibilityRules: [$staticRule],
    );

    $resolver = new SmartTargetResolver(
        policies: $this->policyRepo(),
        accounts: $this->accountRepo(),
        spendReader: $this->spendReader(),
        settings: $this->app->make(RoutingSettingsProvider::class),
        receiptPolicies: $this->receiptPolicies(),
        options: new ControLlmOptions(connection: 'pgsql', locks: new LocksOptions('controllm')),
        budgetPolicy: $this->budgetPolicy(),
        pipeline: $pipeline,
    );

    $lockCountInsideCallback = null;
    $operation = null;
    $wire = null;
    $resolved = $resolver->resolveAndReserve(
        request: new TargetSelectionRequest(
            docType: 'default',
            purpose: 'extraction',
            tier: 'medium',
            spendScopeKey: 'doc_ver:42',
        ),
        reserveCallback: function (ResolvedExecutionTarget $target) use (&$lockCountInsideCallback, &$operation, &$wire, $requests, $periodId): void {
            $lockCountInsideCallback = (int) $this->db->selectOne(
                "SELECT count(*)::int AS cnt FROM pg_locks WHERE locktype = 'advisory' AND pid = pg_backend_pid()",
            )->cnt;

            $plan = new ProviderOperationPlan(
                identity: new RequestIdentity(str_repeat('a', 64), str_repeat('b', 64), OperationPurpose::Generate, 0, (string) Str::uuid7()),
                context: PricingSnapshotFactory::toPinnedContext($target),
                pricing: $target->pricing,
                consumerCorrelationId: 'corr-i1',
                spendScopeKey: 'doc_ver:42',
            );
            $wire = new ProviderWireRequest($plan, 'POST', 'https://api.openai.com/v1/responses', 'https://api.openai.com', ['input' => 'i1'], authScheme: AuthHeaderScheme::Bearer);
            $operation = $requests->authorize($plan, (string) Str::uuid(), 1, $periodId, wire: $wire, spendScopeKey: 'doc_ver:42');
        },
    );

    expect($resolved)->toBeInstanceOf(ResolvedExecutionTarget::class)
        ->and($staticRuleObserved['txLevel'])->toBe(0)
        ->and($staticRuleObserved['advisoryCount'])->toBe(0)
        ->and($lockCountInsideCallback)->toBeGreaterThanOrEqual(2)
        ->and($operation)->not->toBeNull()
        ->and($wire)->not->toBeNull();

    // DirectHttpTransport::send() inside sendOnce() must hold 0 transactions and 0 PG advisory locks
    $httpHookObserved = ['called' => false, 'txLevel' => null, 'advisoryCount' => null];
    $httpFactory = (new HttpFactory)->fake(function () use (&$httpHookObserved) {
        $httpHookObserved['called'] = true;
        $httpHookObserved['txLevel'] = $this->db->transactionLevel();
        $httpHookObserved['advisoryCount'] = (int) $this->db->selectOne(
            "SELECT count(*)::int AS cnt FROM pg_locks WHERE locktype = 'advisory' AND pid = pg_backend_pid()",
        )->cnt;

        return HttpFactory::response(['id' => 'resp_i1', 'status' => 'completed', 'output' => []], 200);
    });

    $gate = new DirectSendGate(
        requests: $requests,
        credentials: $this->app->make(CredentialResolver::class),
        http: new DirectHttpTransport(new WireOptions, new ProviderEndpointPolicy, $httpFactory),
        options: new ControLlmOptions(connection: 'pgsql'),
    );
    $claim = $gate->claimSend($operation, $wire);
    expect($claim->transport)->not->toBeNull();
    $outcome = $claim->transport->sendOnce($wire);

    expect($outcome->status)->toBe(200)
        ->and($httpHookObserved['called'])->toBeTrue()
        ->and($httpHookObserved['txLevel'])->toBe(0)
        ->and($httpHookObserved['advisoryCount'])->toBe(0);
})->group('pg');

it('enforces I-2 missing budget_accounts fail-closed in SmartTargetResolver and atomic ON CONFLICT DO NOTHING in ActivateLlmAccountAction and upsertAccount', function (): void {
    [$provider, , $acc1, $acc2] = seedRoutingGraph($this, 'openai', seedBudgetAccounts: false);
    $requests = $this->requestRepo();
    $finance = $this->financeRepo();

    $spendGuardAlerts = [];
    $alerts = new class($spendGuardAlerts) implements LlmAlertNotifier
    {
        /** @param list<string> $spendGuardAlerts */
        public function __construct(private array &$spendGuardAlerts) {}

        public function notifyAllRoutesExhausted(array $accountSummaries, int $pendingDocuments, ?CarbonImmutable $nextRetryAt): void {}

        public function notifyAllRoutesRecovered(string $resolvedLabel, string $modelKey, bool $force = false): void {}

        public function notifyBillingGroupPaused(string $billingGroupId, array $affectedLabels, string $reason): void {}

        public function notifyBillingGroupRecovered(string $billingGroupId, array $recoveredLabels, string $topUpUsd, string $actor): void {}

        public function notifySpendGuardPaused(string $dedupKey, string $title, string $details): void
        {
            $this->spendGuardAlerts[] = $dedupKey;
        }

        public function notifyBillingDriftWarning(string $accountId, string $accountLabel, string $driftPct, string $ledgerUsd, string $providerUsd): void {}

        public function notifyLowBalance(string $accountId, string $accountLabel, string $remainingUsd, bool $critical): void {}

        public function notifyTopUpRecorded(string $accountLabel, string $topUpUsd, string $actor, string $currentStatus): void {}
    };

    $resolver = new SmartTargetResolver(
        policies: $this->policyRepo(),
        accounts: $this->accountRepo(),
        spendReader: $this->spendReader(),
        settings: $this->app->make(RoutingSettingsProvider::class),
        receiptPolicies: $this->receiptPolicies(),
        alerts: $alerts,
        options: new ControLlmOptions(connection: 'pgsql'),
        budgetPolicy: $this->budgetPolicy(),
    );

    // 1. SmartTargetResolver excludes metered_api accounts lacking budget_accounts (never unlimited) + emits alert
    $exhausted = $resolver->resolveAndReserve(
        request: new TargetSelectionRequest(docType: 'default', purpose: 'extraction', tier: 'medium'),
        reserveCallback: static function (): void {},
    );
    expect($exhausted)->toBeInstanceOf(AllTargetsExhausted::class)
        ->and(array_column($exhausted->diagnostics['rejections'], 'reason'))
        ->toContain('budget_account_missing')
        ->and($spendGuardAlerts)->toContain('budget_account_missing:'.$acc1->id)
        ->and($spendGuardAlerts)->toContain('budget_account_missing:'.$acc2->id);

    // 2. Missing budget_accounts fails closed inside lockAccount() -> OperationDenied('account_policy_missing')
    $planMissing = new ProviderOperationPlan(
        identity: new RequestIdentity(str_repeat('c', 64), str_repeat('d', 64), OperationPurpose::Generate, 0, (string) Str::uuid7()),
        context: new PinnedLlmContext('openai', 'missing-budget-account', 'v1', 'gpt-6-luna', 'smart/1', ['max_output_tokens' => 500], []),
        pricing: new PricingSnapshot('USD', 'catalog/2', OperationPurpose::Generate, 100, 500, 0, true, 1000, 2000, 0, 0, 0, 0, 0, 'test', '2030-01-01T00:00:00+00:00'),
        consumerCorrelationId: 'corr-i2',
    );
    $periodDummy = (string) Str::uuid();
    expect(fn () => $this->db->transaction(fn () => $requests->authorize($planMissing, (string) Str::uuid(), 1, $periodDummy)))
        ->toThrow(OperationDenied::class, 'account_policy_missing');

    // 3. ActivateLlmAccountAction atomically inserts missing budget_accounts row and does not clobber existing row
    $acc1->status = 'balance_exhausted';
    $acc1->save();
    /** @var ActivateLlmAccountAction $activateAction */
    $activateAction = $this->app->make(ActivateLlmAccountAction::class);
    $activateAction->execute($acc1->id, 'ops', 'reactivate missing budget');

    $createdRow = $this->db->table($this->tbl('budget_accounts'))
        ->where('account_id', $acc1->budget_account_id)
        ->first();
    expect($createdRow)->not->toBeNull()
        ->and((int) $createdRow->unknown_count_threshold)->toBe(1);

    $finance->configureAccount($acc2->budget_account_id, 'USD', 5, '50.00000000', 'admin', 'custom policy');
    $acc2->status = 'balance_exhausted';
    $acc2->save();
    $activateAction->execute($acc2->id, 'ops', 'reactivate existing budget');
    $acc2Threshold = (int) $this->db->table($this->tbl('budget_accounts'))
        ->where('account_id', $acc2->budget_account_id)
        ->value('unknown_count_threshold');
    expect($acc2Threshold)->toBe(5);

    // 4. Existing custom policy threshold must not be clobbered by upsertAccount()
    $finance->configureAccount('custom-budget-acct', 'USD', 5, '50.00000000', 'admin', 'custom policy');

    /** @var ExecutionTargetRepository $targetsRepo */
    $targetsRepo = $this->app->make(ExecutionTargetRepository::class);
    $account = $targetsRepo->upsertAccount(
        provider: $provider,
        connection: 'conn-1',
        budgetAccount: 'custom-budget-acct',
        observedAt: '2026-12-12T00:00:00+00:00',
        target: [
            'account_id' => (string) Str::uuid(),
            'provider' => 'openai',
            'billing_mode' => 'metered_api',
            'billing_tier' => 'paid_standard',
            'kind' => 'api',
            'label' => 'synced-acc-i2',
        ],
        summary: [
            'status' => 'active',
            'cooldown_until' => null,
            'active_inflight' => 0,
            'max_concurrency' => 4,
        ],
    );

    $threshold = (int) $this->db->table($this->tbl('budget_accounts'))
        ->where('account_id', 'custom-budget-acct')
        ->value('unknown_count_threshold');

    expect($account->budget_account_id)->toBe('custom-budget-acct')
        ->and($threshold)->toBe(5);
})->group('pg');

it('enforces SpendBudgetCheck guards on metered_api accounts on PG17', function (): void {
    [, $model, $acc1, $acc2, , , $policy] = seedRoutingGraph($this, 'openai');
    $finance = $this->financeRepo();
    $requests = $this->requestRepo();
    $resolver = $this->resolver();

    // Disable acc2 so only acc1 is evaluated deterministically
    $acc2->locally_enabled = false;
    $acc2->save();

    // 1. policy_max_cost_exceeded
    $policy->max_cost_usd_micros = 1;
    $policy->save();
    $r1 = $resolver->resolveAndReserve(
        new TargetSelectionRequest(docType: 'default', purpose: 'extraction', tier: 'medium'),
        static function (): void {},
    );
    expect($r1)->toBeInstanceOf(AllTargetsExhausted::class)
        ->and(array_column($r1->diagnostics['rejections'], 'reason'))->toContain('policy_max_cost_exceeded');

    $policy->max_cost_usd_micros = null;
    $policy->save();

    // 2. insufficient_balance
    $acc1->credit_deposited_micros = 100;
    $acc1->ledger_spent_micros = 100;
    $acc1->save();
    $r2 = $resolver->resolveAndReserve(
        new TargetSelectionRequest(docType: 'default', purpose: 'extraction', tier: 'medium'),
        static function (): void {},
    );
    expect($r2)->toBeInstanceOf(AllTargetsExhausted::class)
        ->and(array_column($r2->diagnostics['rejections'], 'reason'))->toContain('insufficient_balance');

    $acc1->credit_deposited_micros = null;
    $acc1->ledger_spent_micros = 0;
    $acc1->save();

    // 3. max_cost_per_scope_exceeded via real reserved call_scopes row (default maxCostPerScopeUsd = 2.50)
    $periodId = $finance->openPeriod($acc1->budget_account_id, 'USD', '2026-01-01T00:00:00+00:00', '2030-01-01T00:00:00+00:00', '100.00000000');
    $plan = new ProviderOperationPlan(
        identity: new RequestIdentity(str_repeat('2', 64), str_repeat('3', 64), OperationPurpose::Generate, 0, (string) Str::uuid7()),
        context: new PinnedLlmContext('openai', $acc1->budget_account_id, 'v1', $model->model_key, 'smart/1', ['max_output_tokens' => 500_000], [], $acc1->id, 'metered_api', 'paid_standard'),
        pricing: new PricingSnapshot('USD', 'catalog/2', OperationPurpose::Generate, 1_000_000, 500_000, 0, true, 1_000_000, 3_000_000, 0, 0, 0, 0, 0, 'test', '2030-01-01T00:00:00+00:00'),
        consumerCorrelationId: 'corr-spend-scope',
        spendScopeKey: 'doc_ver:9001',
    );
    $wire = new ProviderWireRequest($plan, 'POST', 'https://api.openai.com/v1/responses', 'https://api.openai.com', ['input' => 'scope'], authScheme: AuthHeaderScheme::Bearer);
    $this->db->transaction(fn () => $requests->authorize($plan, (string) Str::uuid(), 1, $periodId, wire: $wire, spendScopeKey: 'doc_ver:9001'));

    $r3 = $resolver->resolveAndReserve(
        new TargetSelectionRequest(docType: 'default', purpose: 'extraction', tier: 'medium', spendScopeKey: 'doc_ver:9001'),
        static function (): void {},
    );
    expect($r3)->toBeInstanceOf(AllTargetsExhausted::class)
        ->and(array_column($r3->diagnostics['rejections'], 'reason'))->toContain('max_cost_per_scope_exceeded');

    // 4. account_daily_budget_exceeded
    $acc1->daily_budget_micros = 1;
    $acc1->save();
    $r4 = $resolver->resolveAndReserve(
        new TargetSelectionRequest(docType: 'default', purpose: 'extraction', tier: 'medium'),
        static function (): void {},
    );
    expect($r4)->toBeInstanceOf(AllTargetsExhausted::class)
        ->and(array_column($r4->diagnostics['rejections'], 'reason'))->toContain('account_daily_budget_exceeded');

    // 5. ten_min_spend_guard_exceeded
    $acc1->daily_budget_micros = null;
    $acc1->ten_min_spend_guard_micros = 1;
    $acc1->save();
    $r5 = $resolver->resolveAndReserve(
        new TargetSelectionRequest(docType: 'default', purpose: 'extraction', tier: 'medium'),
        static function (): void {},
    );
    expect($r5)->toBeInstanceOf(AllTargetsExhausted::class)
        ->and(array_column($r5->diagnostics['rejections'], 'reason'))->toContain('ten_min_spend_guard_exceeded');
})->group('pg');

it('enforces RetryEligibilityPolicy SPI and host slot tightening in RequestRepository::authorize on PG17', function (): void {
    [, $model, $acc1] = seedRoutingGraph($this, 'openai');
    $finance = $this->financeRepo();
    $requests = $this->requestRepo();
    $periodId = $finance->openPeriod($acc1->budget_account_id, 'USD', '2026-01-01T00:00:00+00:00', '2030-01-01T00:00:00+00:00', '100.00000000');

    // Case 1: subscription_quota + subscription_pro + cost_actual=0 BilledError allows retry, using original call snapshot
    $acc1->billing_mode = 'subscription_quota';
    $acc1->billing_tier = 'subscription_pro';
    $acc1->save();

    $subPlan = new ProviderOperationPlan(
        identity: new RequestIdentity(str_repeat('4', 64), str_repeat('5', 64), OperationPurpose::Generate, 0, (string) Str::uuid7()),
        context: new PinnedLlmContext('openai', $acc1->budget_account_id, 'v1', $model->model_key, 'smart/1', ['max_output_tokens' => 500], [], $acc1->id, 'subscription_quota', 'subscription_pro'),
        pricing: new PricingSnapshot('USD', 'catalog/2', OperationPurpose::Generate, 100, 500, 0, true, 0, 0, 0, 0, 0, 0, 0, 'test', '2030-01-01T00:00:00+00:00'),
        consumerCorrelationId: 'corr-retry-sub',
    );
    $subWire = new ProviderWireRequest($subPlan, 'POST', 'https://api.openai.com/v1/responses', 'https://api.openai.com', ['input' => 'sub'], authScheme: AuthHeaderScheme::Bearer);
    $auth1 = $this->db->transaction(fn () => $requests->authorize($subPlan, (string) Str::uuid(), 1, $periodId, wire: $subWire));
    $gate = $this->app->make(DirectSendGate::class);
    expect($gate->claimSend($auth1, $subWire)->transport)->not->toBeNull();
    $this->db->transaction(fn () => $requests->acceptReceiptLocked(new VerifiedReceipt(
        call: $requests->get($auth1->physicalCallId),
        hash: str_repeat('1', 64),
        status: 500,
        body: '{"error":"server_error"}',
        assessment: new ReceiptAssessment(ReceiptOutcome::BilledError, '0.00000000', 'zero_cost_sub_error'),
    )));

    // Even if live account changes to metered_api, retry uses original PinnedLlmContext snapshot
    $acc1->billing_mode = 'metered_api';
    $acc1->billing_tier = 'paid_standard';
    $acc1->save();

    $auth2 = $this->db->transaction(fn () => $requests->authorize($subPlan, (string) Str::uuid(), 1, $periodId, wire: $subWire));
    expect($auth2->physicalCallId)->not->toBe($auth1->physicalCallId);

    // Case 2: subscription_quota with unverified billing_tier fails closed with banned_billing_tier
    $unverifiedPlan = new ProviderOperationPlan(
        identity: new RequestIdentity(str_repeat('6', 64), str_repeat('7', 64), OperationPurpose::Generate, 0, (string) Str::uuid7()),
        context: new PinnedLlmContext('openai', $acc1->budget_account_id, 'v1', $model->model_key, 'smart/1', ['max_output_tokens' => 500], [], $acc1->id, 'subscription_quota', 'unknown_unverified'),
        pricing: new PricingSnapshot('USD', 'catalog/2', OperationPurpose::Generate, 100, 500, 0, true, 0, 0, 0, 0, 0, 0, 0, 'test', '2030-01-01T00:00:00+00:00'),
        consumerCorrelationId: 'corr-retry-unv',
    );
    $unverifiedWire = new ProviderWireRequest($unverifiedPlan, 'POST', 'https://api.openai.com/v1/responses', 'https://api.openai.com', ['input' => 'unv'], authScheme: AuthHeaderScheme::Bearer);
    $unvAuth = $this->db->transaction(fn () => $requests->authorize($unverifiedPlan, (string) Str::uuid(), 1, $periodId, wire: $unverifiedWire));
    expect($gate->claimSend($unvAuth, $unverifiedWire)->transport)->not->toBeNull();
    $this->db->transaction(fn () => $requests->acceptReceiptLocked(new VerifiedReceipt(
        call: $requests->get($unvAuth->physicalCallId),
        hash: str_repeat('2', 64),
        status: 500,
        body: '{"error":"server_error"}',
        assessment: new ReceiptAssessment(ReceiptOutcome::BilledError, '0.00000000', 'zero_cost_error'),
    )));
    expect(fn () => $this->db->transaction(fn () => $requests->authorize($unverifiedPlan, (string) Str::uuid(), 1, $periodId, wire: $unverifiedWire)))
        ->toThrow(OperationDenied::class, 'banned_billing_tier');

    // Case 3: host RetryEligibilityPolicy slot tightens CompositeRetryEligibilityPolicy via Extensions
    $hostDeny = new class implements RetryEligibilityPolicy
    {
        public function decide(RetryCandidate $candidate): RetryDecision
        {
            return RetryDecision::deny('host_retry_blocked');
        }
    };
    $baseExtensions = $this->app->make(Extensions::class);
    $this->app->instance(Extensions::class, new readonly class($baseExtensions, $hostDeny) implements Extensions
    {
        public function __construct(
            private Extensions $inner,
            private RetryEligibilityPolicy $hostPolicy,
        ) {}

        public function contributions(string $slot): array
        {
            return $this->inner->contributions($slot);
        }

        public function resolve(string $slot): array
        {
            $resolved = $this->inner->resolve($slot);
            if ($slot === RetryEligibilityPolicy::class) {
                $resolved[] = $this->hostPolicy;
            }

            return $resolved;
        }

        public function handlerKeys(string $slot): array
        {
            return $this->inner->handlerKeys($slot);
        }

        public function handler(string $slot, string $key): object
        {
            return $this->inner->handler($slot, $key);
        }

        public function handlerClass(string $slot, string $key): string
        {
            return $this->inner->handlerClass($slot, $key);
        }
    });

    $tightenedRequests = $this->requestRepo();
    expect($gate->claimSend($auth2, $subWire)->transport)->not->toBeNull();
    $this->db->transaction(fn () => $tightenedRequests->acceptReceiptLocked(new VerifiedReceipt(
        call: $tightenedRequests->get($auth2->physicalCallId),
        hash: str_repeat('3', 64),
        status: 500,
        body: '{"error":"server_error"}',
        assessment: new ReceiptAssessment(ReceiptOutcome::BilledError, '0.00000000', 'zero_cost_sub_error'),
    )));
    expect(fn () => $this->db->transaction(fn () => $tightenedRequests->authorize($subPlan, (string) Str::uuid(), 1, $periodId, wire: $subWire)))
        ->toThrow(OperationDenied::class, 'host_retry_blocked');
})->group('pg');

it('evaluates I-3 quota windows and auto-reactivates expired quota_exhausted accounts cleanly', function (): void {
    [$provider, $model, $acc1, $acc2, $target1, $target2] = seedRoutingGraph($this, 'openai');

    $clock = CarbonImmutable::parse('2026-12-12T12:00:00+00:00');
    $acc1->billing_mode = 'subscription_quota';
    $acc1->status = 'quota_exhausted';
    $acc1->cooldown_until = $clock->subMinutes(5);
    $acc1->save();

    $acc2->billing_mode = 'subscription_quota';
    $acc2->save();

    // Put exhausted 5h snapshot on acc2 so acc1 (after auto-reactivation) wins deterministically
    LlmAccountQuotaSnapshot::on('pgsql')->create([
        'account_id' => $acc2->id,
        'quota_group' => 'default',
        'window_5h_state' => 'exhausted',
        'window_5h_used_fraction' => 1.0,
        'window_5h_resets_at' => $clock->addHour(),
        'synced_at' => $clock,
    ]);

    $resolved = $this->resolver()->resolve(
        new TargetSelectionRequest(docType: 'default', purpose: 'extraction', tier: 'medium'),
        $clock,
    );

    expect($resolved)->toBeInstanceOf(ResolvedExecutionTarget::class)
        ->and($resolved->target->id)->toBe($target1->id);

    $acc1->refresh();
    expect($acc1->status)->toBe('active');
})->group('pg');

it('enforces I-4 Gemini 402 billing group pause and post-claim top-up guard on PG17', function (): void {
    [$provider, $model, $acc1, $acc2] = seedRoutingGraph($this, 'gemini');
    $finance = $this->financeRepo();
    $requests = $this->requestRepo();

    $pausedGroups = [];
    $alerts = new class($pausedGroups) implements LlmAlertNotifier
    {
        /** @param list<string> $pausedGroups */
        public function __construct(private array &$pausedGroups) {}

        public function notifyAllRoutesExhausted(array $accountSummaries, int $pendingDocuments, ?CarbonImmutable $nextRetryAt): void {}

        public function notifyAllRoutesRecovered(string $resolvedLabel, string $modelKey, bool $force = false): void {}

        public function notifyBillingGroupPaused(string $billingGroupId, array $affectedLabels, string $reason): void
        {
            $this->pausedGroups[] = $billingGroupId;
        }

        public function notifyBillingGroupRecovered(string $billingGroupId, array $recoveredLabels, string $topUpUsd, string $actor): void {}

        public function notifySpendGuardPaused(string $dedupKey, string $title, string $details): void {}

        public function notifyBillingDriftWarning(string $accountId, string $accountLabel, string $driftPct, string $ledgerUsd, string $providerUsd): void {}

        public function notifyLowBalance(string $accountId, string $accountLabel, string $remainingUsd, bool $critical): void {}

        public function notifyTopUpRecorded(string $accountLabel, string $topUpUsd, string $actor, string $currentStatus): void {}
    };

    $resolver = new SmartTargetResolver(
        policies: $this->policyRepo(),
        accounts: $this->accountRepo(),
        spendReader: $this->spendReader(),
        settings: $this->app->make(RoutingSettingsProvider::class),
        receiptPolicies: $this->receiptPolicies(),
        alerts: $alerts,
    );

    // Part A: 402 prepay error pauses the entire billing group
    $resolver->handleProviderFailure(
        account: $acc1,
        providerCode: 'gemini',
        httpStatus: 402,
        body: '{"error":{"status":"FAILED_PRECONDITION","message":"Prepay credits exhausted"}}',
    );

    $acc1->refresh();
    $acc2->refresh();
    expect($acc1->status)->toBe('balance_exhausted')
        ->and($acc2->status)->toBe('balance_exhausted')
        ->and($pausedGroups)->toBe(['gem-group-1']);

    // Part B: post-claim top-up prevents stale BilledError receipt from re-pausing
    $acc1->status = 'active';
    $acc1->save();
    $acc2->status = 'active';
    $acc2->save();

    $finance->configureAccount($acc1->budget_account_id, 'USD', 2, '100.00000000', 'test', 'i4 topup');
    $periodId = $finance->openPeriod($acc1->budget_account_id, 'USD', '2026-01-01T00:00:00+00:00', '2030-01-01T00:00:00+00:00', '100.00000000');

    $plan = new ProviderOperationPlan(
        identity: new RequestIdentity(str_repeat('e', 64), str_repeat('f', 64), OperationPurpose::Generate, 0, (string) Str::uuid7()),
        context: new PinnedLlmContext('gemini', $acc1->budget_account_id, 'v1', $model->model_key, 'smart/1', ['max_output_tokens' => 1000], [], $acc1->id),
        pricing: new PricingSnapshot('USD', 'catalog/2', OperationPurpose::Generate, 1000, 1000, 0, true, 1000, 5000, 0, 0, 0, 0, 0, 'test', '2030-01-01T00:00:00+00:00'),
        consumerCorrelationId: 'corr-i4-topup',
    );
    $wire = new ProviderWireRequest($plan, 'POST', 'https://generativelanguage.googleapis.com/v1/models/x:generateContent', 'https://generativelanguage.googleapis.com', ['contents' => []]);
    $auth = $this->db->transaction(fn () => $requests->authorize($plan, (string) Str::uuid(), 1, $periodId, wire: $wire));

    $claimTime = CarbonImmutable::parse('2026-12-12T10:00:00+00:00');
    $this->db->update(
        "UPDATE {$this->tbl('provider_calls')} SET send_claimed_at = ?::timestamptz WHERE physical_call_id = ?",
        [$claimTime->format('Y-m-d H:i:s.uP'), $auth->physicalCallId],
    );
    $this->db->insert(
        "INSERT INTO {$this->tbl('financial_actions')} (id, account_id, currency, action, actor, reason, details, details_schema_version, occurred_at)
         VALUES (?, ?, 'USD', 'credit_top_up', 'admin', 'topup after claim', ?::jsonb, 1, ?::timestamptz)",
        [
            (string) Str::uuid(),
            $acc1->budget_account_id,
            json_encode(['billing_group_id' => 'gem-group-1'], JSON_THROW_ON_ERROR),
            $claimTime->addMinutes(2)->format('Y-m-d H:i:s.uP'),
        ],
    );

    $call = $requests->get($auth->physicalCallId);
    $receipt = new VerifiedReceipt(
        call: $call,
        hash: str_repeat('9', 64),
        status: 402,
        body: '{"error":{"status":"FAILED_PRECONDITION"}}',
        assessment: new ReceiptAssessment(ReceiptOutcome::BilledError, '0.00000000', 'billed_402'),
    );

    $resolver->handleBilledErrorReceipt($receipt);
    $acc1->refresh();
    expect($acc1->status)->toBe('active');
})->group('pg');

it('executes I-5 resolveWithFailover excluding failed target and stopping at maxHops', function (): void {
    [$provider, $model, $acc1, $acc2, $target1, $target2] = seedRoutingGraph($this, 'openai');
    $resolver = $this->resolver();

    $seenTargets = [];
    $winner = $resolver->resolveWithFailover(
        request: new TargetSelectionRequest(docType: 'default', purpose: 'extraction', tier: 'medium'),
        attemptRunner: function (ResolvedExecutionTarget $resolved) use (&$seenTargets, $target1): array {
            $seenTargets[] = $resolved->target->id;
            if ($resolved->target->id === $target1->id) {
                return ['ok' => false, 'status' => 429, 'body' => 'rate limited', 'headers' => ['Retry-After' => '30']];
            }

            return ['ok' => true, 'result' => 'done'];
        },
        maxHops: 2,
    );

    expect($winner)->toBe(['ok' => true, 'result' => 'done'])
        ->and($seenTargets)->toBe([$target1->id, $target2->id]);

    // Exhausting maxHops=0 after a single failure returns FailoverExecutionFailure
    $acc1->status = 'active';
    $acc1->cooldown_until = null;
    $acc1->save();

    $exhausted = $resolver->resolveWithFailover(
        request: new TargetSelectionRequest(docType: 'default', purpose: 'extraction', tier: 'medium'),
        attemptRunner: static fn (): array => ['ok' => false, 'status' => 503, 'body' => 'unavailable'],
        maxHops: 0,
    );

    expect($exhausted)->toBeInstanceOf(FailoverExecutionFailure::class)
        ->and($exhausted->reason)->toBe('max_failover_hops_reached');
})->group('pg');

it('enforces async operation webhook_event_ids deduplication and AsyncOperationWake SPI on PG17', function (): void {
    $catalogAccount = seedPgOpenAiAccount($this, 'acct-pg-s7');
    $finance = $this->financeRepo();
    $requests = $this->requestRepo();

    $finance->configureAccount('acct-pg-s7', 'USD', 2, '100.00000000', 'test', 's7 webhook');
    $periodId = $finance->openPeriod('acct-pg-s7', 'USD', '2026-01-01T00:00:00+00:00', '2030-01-01T00:00:00+00:00', '100.00000000');

    $plan = new ProviderOperationPlan(
        identity: new RequestIdentity(str_repeat('7', 64), str_repeat('8', 64), OperationPurpose::Generate, 0, (string) Str::uuid7()),
        context: new PinnedLlmContext('openai', 'acct-pg-s7', 'v1', 'gpt-6-luna', 'smart/1', ['max_output_tokens' => 500], [], $catalogAccount->id),
        pricing: new PricingSnapshot('USD', 'catalog/2', OperationPurpose::Generate, 500, 500, 0, true, 1000, 2000, 0, 0, 0, 0, 0, 'test', '2030-01-01T00:00:00+00:00'),
        consumerCorrelationId: 'corr-s7',
    );
    $wire = new ProviderWireRequest($plan, 'POST', 'https://api.openai.com/v1/responses', 'https://api.openai.com', ['input' => 'webhook'], authScheme: AuthHeaderScheme::Bearer);
    $auth = $this->db->transaction(fn () => $requests->authorize($plan, (string) Str::uuid(), 1, $periodId, wire: $wire));

    $jobId = (string) Str::uuid();
    $eventId = (string) Str::uuid();
    $this->db->insert(
        "INSERT INTO {$this->tbl('async_operations')} (physical_call_id, connection_id, operation_kind, idempotency_key, request_sha256, remote_job_id, remote_status, deadline_at)
         VALUES (?, 'default', 'async_job', ?, decode(repeat('ab', 32), 'hex'), ?, 'running', clock_timestamp() + interval '1 hour')",
        [$auth->physicalCallId, 'idem-'.$auth->physicalCallId, $jobId],
    );

    $wokenCalls = [];
    $wake = new class($wokenCalls) implements AsyncOperationWake
    {
        /** @param list<string> $wokenCalls */
        public function __construct(private array &$wokenCalls) {}

        public function wakeForPhysicalCall(string $physicalCallId): bool
        {
            $this->wokenCalls[] = $physicalCallId;

            return true;
        }
    };

    $ops = $this->app->make(AsyncOperationRepository::class);
    $first = $this->db->transaction(static function () use ($ops, $wake, $jobId, $eventId): array {
        $result = $ops->recordWebhook('default', $jobId, $eventId, AsyncOperationStatus::Completed);
        if ($result['outcome'] === 'updated' && $result['physical_call_id'] !== null) {
            $wake->wakeForPhysicalCall($result['physical_call_id']);
        }

        return $result;
    });
    $second = $this->db->transaction(static fn (): array => $ops->recordWebhook('default', $jobId, $eventId, AsyncOperationStatus::Completed));

    expect($first['outcome'])->toBe('updated')
        ->and($first['physical_call_id'])->toBe($auth->physicalCallId)
        ->and($second['outcome'])->toBe('duplicate')
        ->and($wokenCalls)->toBe([$auth->physicalCallId]);
})->group('pg');

it('separates a document rejection from a catalog without selectable accounts', function (): void {
    [, , $first, $second] = seedRoutingGraph($this);
    $resolver = $this->resolver();
    $request = new TargetSelectionRequest(docType: 'default', purpose: 'extraction', tier: 'medium', excludedAccountIds: [$first->id, $second->id]);
    $local = $resolver->resolve($request);
    expect($local)->toBeInstanceOf(AllTargetsExhausted::class)
        ->and($local->diagnostics['no_selectable_accounts'])->toBeFalse();

    $first->locally_enabled = false;
    $first->save();
    $second->locally_enabled = false;
    $second->save();
    $global = $resolver->resolve($request);
    expect($global)->toBeInstanceOf(AllTargetsExhausted::class)
        ->and($global->diagnostics['no_selectable_accounts'])->toBeTrue();
})->group('pg');
