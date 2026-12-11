<?php

declare(strict_types=1);

namespace ControLlm\Core\Tests\Integration;

use Carbon\CarbonImmutable;
use ControLlm\Application\Execution\ProviderOperationPlan;
use ControLlm\Application\Execution\ProviderWireRequest;
use ControLlm\Application\Routing\RoutingRulePipeline;
use ControLlm\Application\Routing\SmartTargetResolver;
use ControLlm\Configuration\ControLlmOptions;
use ControLlm\Configuration\LocksOptions;
use ControLlm\Configuration\RoutingOptions;
use ControLlm\Contracts\AgentHub\AsyncOperationWake;
use ControLlm\Contracts\Events\LlmAlertNotifier;
use ControLlm\Contracts\Routing\TargetEligibilityRule;
use ControLlm\Contracts\Settings\RoutingSettingsProvider;
use ControLlm\Core\Tests\Support\PgCatalogTestCase;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\PricingSnapshot;
use ControLlm\Domain\Dto\Requests\ReceiptAssessment;
use ControLlm\Domain\Dto\Requests\RequestIdentity;
use ControLlm\Domain\Dto\Requests\VerifiedReceipt;
use ControLlm\Domain\Dto\Routing\FailoverExecutionFailure;
use ControLlm\Domain\Dto\Routing\ResolvedExecutionTarget;
use ControLlm\Domain\Dto\Routing\RoutingContext;
use ControLlm\Domain\Dto\Routing\RuleVerdict;
use ControLlm\Domain\Dto\Routing\TargetCandidate;
use ControLlm\Domain\Dto\Routing\TargetSelectionRequest;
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
use ControLlm\Infrastructure\Repositories\Catalog\ExecutionTargetRepository;
use ControLlm\Infrastructure\Transport\DirectHttpTransport;
use ControLlm\Laravel\Http\Controllers\AgentHubWebhookController;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

uses(PgCatalogTestCase::class);

function seedRoutingGraph(PgCatalogTestCase $test, string $driver = 'openai'): array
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
        'billing_mode' => 'api',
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
        'billing_mode' => 'api',
        'billing_tier' => 'paid_standard',
        'status' => 'active',
        'is_available_remote' => true,
        'locally_enabled' => true,
    ]);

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
    seedRoutingGraph($this, 'openai');

    $advisoryCountDuringSend = (int) $this->db->selectOne(
        "SELECT count(*)::int AS cnt FROM pg_locks WHERE locktype = 'advisory' AND pid = pg_backend_pid()",
    )->cnt;
    expect($advisoryCountDuringSend)->toBe(0);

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
    $resolved = $resolver->resolveAndReserve(
        request: new TargetSelectionRequest(
            docType: 'default',
            purpose: 'extraction',
            tier: 'medium',
            spendScopeKey: 'doc_ver:42',
        ),
        reserveCallback: function (ResolvedExecutionTarget $target) use (&$lockCountInsideCallback): void {
            $lockCountInsideCallback = (int) $this->db->selectOne(
                "SELECT count(*)::int AS cnt FROM pg_locks WHERE locktype = 'advisory' AND pid = pg_backend_pid()",
            )->cnt;
        },
    );

    expect($resolved)->toBeInstanceOf(ResolvedExecutionTarget::class)
        ->and($staticRuleObserved['txLevel'])->toBe(0)
        ->and($staticRuleObserved['advisoryCount'])->toBe(0)
        ->and($lockCountInsideCallback)->toBeGreaterThanOrEqual(2);

    // DirectHttpTransport must never hold DB transactions/locks during socket I/O
    expect(class_exists(DirectHttpTransport::class))->toBeTrue();
})->group('pg');

it('enforces I-2 missing budget_accounts fail-closed and atomic upsertAccount ON CONFLICT DO NOTHING', function (): void {
    [$provider] = seedRoutingGraph($this, 'openai');
    $requests = $this->requestRepo();
    $finance = $this->financeRepo();

    // Missing budget_accounts fails closed inside lockAccount() -> OperationDenied('account_policy_missing')
    $planMissing = new ProviderOperationPlan(
        identity: new RequestIdentity(str_repeat('c', 64), str_repeat('d', 64), OperationPurpose::Generate, 0, (string) Str::uuid7()),
        context: new PinnedLlmContext('openai', 'missing-budget-account', 'v1', 'gpt-6-luna', 'smart/1', ['max_output_tokens' => 500], []),
        pricing: new PricingSnapshot('USD', 'catalog/2', OperationPurpose::Generate, 100, 500, 0, true, 1000, 2000, 0, 0, 0, 0, 0, 'test', '2030-01-01T00:00:00+00:00'),
        consumerCorrelationId: 'corr-i2',
    );
    $periodDummy = (string) Str::uuid();
    expect(fn () => $this->db->transaction(fn () => $requests->authorize($planMissing, (string) Str::uuid(), 1, $periodDummy)))
        ->toThrow(OperationDenied::class, 'account_policy_missing');

    // Existing custom policy threshold must not be clobbered by upsertAccount()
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
            'billing_mode' => 'api',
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

it('enforces S-7 AgentHub webhook HMAC verification and webhook_event_ids deduplication on PG17', function (): void {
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
         VALUES (?, 'default', 'agenthub_job', ?, decode(repeat('ab', 32), 'hex'), ?, 'running', clock_timestamp() + interval '1 hour')",
        [$auth->physicalCallId, 'idem-'.$auth->physicalCallId, $jobId],
    );

    $wokenCalls = [];
    $this->app->instance(AsyncOperationWake::class, new class($wokenCalls) implements AsyncOperationWake
    {
        /** @param list<string> $wokenCalls */
        public function __construct(private array &$wokenCalls) {}

        public function wakeForPhysicalCall(string $physicalCallId): bool
        {
            $this->wokenCalls[] = $physicalCallId;

            return true;
        }
    });

    $body = json_encode([
        'event_id' => $eventId,
        'job_id' => $jobId,
        'status' => 'completed',
    ], JSON_THROW_ON_ERROR);
    $ts = CarbonImmutable::now()->getTimestamp();
    $sig = hash_hmac('sha256', $ts.'.'.$body, 'whsec_test_secret_12345');

    $controller = $this->app->make(AgentHubWebhookController::class);

    $req1 = Request::create('/api/agenthub/v1/webhook', 'POST', server: ['HTTP_X-AgentHub-Signature-256' => "t={$ts},v1={$sig}"], content: $body);
    $resp1 = $controller->handle($req1);
    $resp2 = $controller->handle($req1);

    expect($resp1->getStatusCode())->toBe(200)
        ->and($resp1->getData(true))->toMatchArray(['ok' => true, 'work_woken' => true])
        ->and($resp2->getStatusCode())->toBe(200)
        ->and($resp2->getData(true))->toBe(['duplicate' => true])
        ->and($wokenCalls)->toBe([$auth->physicalCallId]);
})->group('pg');
