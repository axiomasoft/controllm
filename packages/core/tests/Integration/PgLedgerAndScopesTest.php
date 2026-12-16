<?php

declare(strict_types=1);

namespace ControLlm\Core\Tests\Integration;

use Carbon\CarbonImmutable;
use ControLlm\Application\Execution\ProviderOperationPlan;
use ControLlm\Application\Execution\ProviderTransportOutcome;
use ControLlm\Application\Execution\ProviderWireRequest;
use ControLlm\Core\Tests\Support\PgCatalogTestCase;
use ControLlm\Database\SchemaTables;
use ControLlm\Database\Seeders\ControLlmCatalogSeeder;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\PricingSnapshot;
use ControLlm\Domain\Dto\Requests\RequestIdentity;
use ControLlm\Domain\Enums\AuthHeaderScheme;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Domain\Enums\ProviderSendDenial;
use ControLlm\Domain\Enums\ProviderTransportFailure;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use ControLlm\Infrastructure\Eloquent\LlmModel;
use ControLlm\Infrastructure\Eloquent\LlmRoutingPolicy;
use ControLlm\Infrastructure\Eloquent\Provider;
use ControLlm\Infrastructure\Transport\DirectSendGate;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;

uses(PgCatalogTestCase::class);

function makePgWireRequest(string $account = 'acct-pg-1', ?string $catalogAccountId = null, ?string $replayIntent = null): ProviderWireRequest
{
    $identity = new RequestIdentity(
        recipeHash: str_repeat('a', 64),
        inputHash: str_repeat('b', 64),
        purpose: OperationPurpose::Generate,
        semanticReaskOrdinal: 0,
        replayIntentId: $replayIntent ?? (string) Str::uuid7(),
    );

    $context = new PinnedLlmContext(
        provider: 'openai',
        account: $account,
        apiVersion: 'v1',
        model: 'gpt-6-luna',
        routePolicyVersion: 'smart/1',
        options: ['max_output_tokens' => 1000],
        thinking: [],
        catalogAccountId: $catalogAccountId,
    );

    $pricing = new PricingSnapshot(
        currency: 'USD',
        version: 'catalog/2',
        purpose: OperationPurpose::Generate,
        inputMaxTokens: 1000,
        outputMaxTokens: 1000,
        thinkingMaxTokens: 0,
        thinkingIncludedInOutput: true,
        inputPerMillion: 1000,
        outputPerMillion: 5000,
        thinkingPerMillion: 0,
        fixedCharge: 0,
        cacheCreateCharge: 0,
        storageTokenHoursMax: 0,
        storagePerTokenHour: 0,
        boundEvidence: 'pg-test',
        validUntil: '2030-01-01T00:00:00+00:00',
    );

    $plan = new ProviderOperationPlan(
        identity: $identity,
        context: $context,
        pricing: $pricing,
        consumerCorrelationId: 'corr-pg-'.bin2hex(random_bytes(4)),
    );

    return new ProviderWireRequest(
        operation: $plan,
        method: 'POST',
        endpoint: 'https://api.openai.com/v1/responses',
        allowedOrigin: 'https://api.openai.com',
        body: ['input' => 'hello pg'],
        authScheme: AuthHeaderScheme::Bearer,
    );
}

function seedPgOpenAiAccount(PgCatalogTestCase $test, string $budgetAccountId = 'acct-pg-1'): LlmAccount
{
    $provider = Provider::on('pgsql')->firstOrCreate(
        ['code' => 'openai'],
        [
            'driver' => 'openai',
            'transport_kind' => 'direct_api',
            'base_url' => 'https://api.openai.com',
            'connection_config' => ['api_version' => 'v1'],
            'is_active' => true,
        ],
    );

    return LlmAccount::on('pgsql')->create([
        'provider_id' => $provider->id,
        'execution_via' => 'direct_api',
        'label' => 'openai-pg-'.$budgetAccountId,
        'credential_key' => 'test_direct_key',
        'budget_account_id' => $budgetAccountId,
        'billing_mode' => 'api',
        'billing_tier' => 'paid_standard',
        'status' => 'active',
        'is_available_remote' => true,
        'locally_enabled' => true,
    ]);
}

it('enforces S-1 single claim and S-5 transport outcome safety on PG17', function (): void {
    $catalogAccount = seedPgOpenAiAccount($this, 'acct-pg-s1');
    $finance = $this->financeRepo();
    $requests = $this->requestRepo();

    $finance->configureAccount('acct-pg-s1', 'USD', 2, '100.00000000', 'test', 's1 test');
    $periodId = $finance->openPeriod('acct-pg-s1', 'USD', '2026-01-01T00:00:00+00:00', '2030-01-01T00:00:00+00:00', '100.00000000');

    $wire = makePgWireRequest('acct-pg-s1', $catalogAccount->id);
    $auth = $this->db->transaction(fn () => $requests->authorize(
        plan: $wire->operation,
        attempt: (string) Str::uuid(),
        generation: 1,
        periodId: $periodId,
        wire: $wire,
        spendScopeKey: 'scope:s1',
    ));

    /** @var DirectSendGate $gate */
    $gate = $this->app->make(DirectSendGate::class);
    $first = $gate->claimSend($auth, $wire);
    $second = $gate->claimSend($auth, $wire);

    expect($first->transport)->not->toBeNull()
        ->and($first->denial)->toBeNull()
        ->and($second->transport)->toBeNull()
        ->and($second->denial)->toBe(ProviderSendDenial::AlreadyClaimed);

    $gate->recordTransportOutcome(
        $auth->physicalCallId,
        new ProviderTransportOutcome(
            physicalCallId: $auth->physicalCallId,
            status: null,
            body: null,
            failure: ProviderTransportFailure::Timeout,
        ),
    );

    expect($requests->get($auth->physicalCallId)->claimed)->toBeTrue();
})->group('pg');

it('enforces S-4 interruptLocked semantics and TOCTOU safety on PG17', function (): void {
    $catalogAccount = seedPgOpenAiAccount($this, 'acct-pg-s4');
    $finance = $this->financeRepo();
    $requests = $this->requestRepo();

    $finance->configureAccount('acct-pg-s4', 'USD', 3, '100.00000000', 'test', 's4 test');
    $periodId = $finance->openPeriod('acct-pg-s4', 'USD', '2026-01-01T00:00:00+00:00', '2030-01-01T00:00:00+00:00', '100.00000000');

    // Case A: unclaimed authorization interrupted -> not_sent
    $wireUnclaimed = makePgWireRequest('acct-pg-s4', $catalogAccount->id);
    $authUnclaimed = $this->db->transaction(fn () => $requests->authorize(
        plan: $wireUnclaimed->operation,
        attempt: (string) Str::uuid(),
        generation: 1,
        periodId: $periodId,
        wire: $wireUnclaimed,
    ));

    $this->db->transaction(function () use ($requests, $authUnclaimed): void {
        $call = $requests->get($authUnclaimed->physicalCallId);
        $requests->interruptLocked($call, provedNotSent: false);
    });

    $unclaimedAfter = $requests->get($authUnclaimed->physicalCallId);
    expect($unclaimedAfter->outcome)->toBe('not_sent');

    // Case B: claimed authorization with provedNotSent: true -> settled $0 & outcome not_sent
    $wireClaimed = makePgWireRequest('acct-pg-s4', $catalogAccount->id);
    $authClaimed = $this->db->transaction(fn () => $requests->authorize(
        plan: $wireClaimed->operation,
        attempt: (string) Str::uuid(),
        generation: 1,
        periodId: $periodId,
        wire: $wireClaimed,
    ));

    /** @var DirectSendGate $gate */
    $gate = $this->app->make(DirectSendGate::class);
    expect($gate->claimSend($authClaimed, $wireClaimed)->transport)->not->toBeNull();

    $this->db->transaction(function () use ($requests, $authClaimed): void {
        $call = $requests->get($authClaimed->physicalCallId);
        $requests->interruptLocked($call, provedNotSent: true);
    });

    $claimedAfter = $requests->get($authClaimed->physicalCallId);
    expect($claimedAfter->outcome)->toBe('not_sent');

    // Case C: TOCTOU - once sent_at is already stamped, interruptLocked must be a no-op
    $wireSent = makePgWireRequest('acct-pg-s4', $catalogAccount->id);
    $authSent = $this->db->transaction(fn () => $requests->authorize(
        plan: $wireSent->operation,
        attempt: (string) Str::uuid(),
        generation: 1,
        periodId: $periodId,
        wire: $wireSent,
    ));
    $this->db->update(
        "UPDATE {$this->tbl('provider_calls')} SET sent_at = clock_timestamp() WHERE physical_call_id = ?",
        [$authSent->physicalCallId],
    );

    $this->db->transaction(function () use ($requests, $authSent): void {
        $call = $requests->get($authSent->physicalCallId);
        $requests->interruptLocked($call, provedNotSent: true);
    });

    expect($requests->get($authSent->physicalCallId)->outcome)->toBeNull();
})->group('pg');

it('enforces call_scopes immutability, expiry check, and bounded pruning on PG17', function (): void {
    $catalogAccount = seedPgOpenAiAccount($this, 'acct-pg-scopes');
    $finance = $this->financeRepo();
    $requests = $this->requestRepo();
    $scopes = $this->callScopeRepo();

    $finance->configureAccount('acct-pg-scopes', 'USD', 2, '100.00000000', 'test', 'scopes test');
    $periodId = $finance->openPeriod('acct-pg-scopes', 'USD', '2026-01-01T00:00:00+00:00', '2030-01-01T00:00:00+00:00', '100.00000000');

    $wireScoped = makePgWireRequest('acct-pg-scopes', $catalogAccount->id);
    $authScoped = $this->db->transaction(fn () => $requests->authorize(
        plan: $wireScoped->operation,
        attempt: (string) Str::uuid(),
        generation: 1,
        periodId: $periodId,
        wire: $wireScoped,
        spendScopeKey: 'doc_ver:99',
    ));

    $wireUnscoped = makePgWireRequest('acct-pg-scopes', $catalogAccount->id);
    $authUnscoped = $this->db->transaction(fn () => $requests->authorize(
        plan: $wireUnscoped->operation,
        attempt: (string) Str::uuid(),
        generation: 1,
        periodId: $periodId,
        wire: $wireUnscoped,
    ));

    $scopesTable = $this->tbl('call_scopes');

    // Mutating existing spend_scope_key violates call_scope_guard trigger
    expect(fn () => $this->db->update(
        "UPDATE {$scopesTable} SET spend_scope_key = 'doc_ver:100' WHERE physical_call_id = ?",
        [$authScoped->physicalCallId],
    ))->toThrow(QueryException::class, 'spend scope is immutable');

    // Setting expires_at with NULL provider_state violates call_scopes_expiry_check
    expect(fn () => $this->db->insert(
        "INSERT INTO {$scopesTable} (physical_call_id, provider_state, expires_at) VALUES (?, NULL, clock_timestamp())",
        [$authUnscoped->physicalCallId],
    ))->toThrow(QueryException::class, 'call_scopes_expiry_check');

    $past = CarbonImmutable::parse('2026-01-01T00:00:00+00:00');
    $scopes->putProviderState($authScoped->physicalCallId, '{"cursor":"old"}', $past, ttlDays: 1);
    $scopes->putProviderState($authUnscoped->physicalCallId, '{"cursor":"ephemeral"}', $past, ttlDays: 1);

    $pruned = $scopes->pruneExpired(CarbonImmutable::parse('2026-01-05T00:00:00+00:00'), batchSize: 10);
    expect($pruned)->toBe(2);

    $scopedRow = $this->db->table($scopesTable)->where('physical_call_id', $authScoped->physicalCallId)->first();
    $unscopedRow = $this->db->table($scopesTable)->where('physical_call_id', $authUnscoped->physicalCallId)->first();

    expect($scopedRow)->not->toBeNull()
        ->and($scopedRow->spend_scope_key)->toBe('doc_ver:99')
        ->and($scopedRow->provider_state)->toBeNull()
        ->and($scopedRow->expires_at)->toBeNull()
        ->and($unscopedRow)->toBeNull();
})->group('pg');

it('enforces PG17 triggers, jsonb criteria checks, append-only actions, and banned tier check', function (): void {
    $catalogAccount = seedPgOpenAiAccount($this, 'acct-pg-triggers');
    $finance = $this->financeRepo();
    $requests = $this->requestRepo();

    $finance->configureAccount('acct-pg-triggers', 'USD', 2, '100.00000000', 'test', 'triggers test');
    $periodId = $finance->openPeriod('acct-pg-triggers', 'USD', '2026-01-01T00:00:00+00:00', '2030-01-01T00:00:00+00:00', '100.00000000');

    // 1. financial_actions is append-only
    $actionsTable = $this->tbl('financial_actions');
    expect(fn () => $this->db->update("UPDATE {$actionsTable} SET reason = 'tampered'"))
        ->toThrow(QueryException::class, 'append-only');
    expect(fn () => $this->db->delete("DELETE FROM {$actionsTable}"))
        ->toThrow(QueryException::class, 'Financial provenance is immutable');

    // 2. accounts_banned_tier_check blocks free_noncommercial
    expect(fn () => $this->db->update(
        "UPDATE {$this->tbl('accounts')} SET billing_tier = 'free_noncommercial' WHERE id = ?",
        [$catalogAccount->id],
    ))->toThrow(QueryException::class, 'accounts_banned_tier_check');

    // 3. wire_fingerprint is immutable after send_claimed_at is set
    $wire = makePgWireRequest('acct-pg-triggers', $catalogAccount->id);
    $auth = $this->db->transaction(fn () => $requests->authorize(
        plan: $wire->operation,
        attempt: (string) Str::uuid(),
        generation: 1,
        periodId: $periodId,
        wire: $wire,
    ));
    /** @var DirectSendGate $gate */
    $gate = $this->app->make(DirectSendGate::class);
    expect($gate->claimSend($auth, $wire)->transport)->not->toBeNull();

    expect(fn () => $this->db->update(
        "UPDATE {$this->tbl('provider_calls')} SET wire_fingerprint = repeat('f', 64) WHERE physical_call_id = ?",
        [$auth->physicalCallId],
    ))->toThrow(QueryException::class);

    // 4. routing_policies criteria CHECK rejects non-numeric/inverted bounds + revision trigger bumps on UPDATE
    $model = LlmModel::on('pgsql')->create([
        'model_key' => 'gpt-6-trigger-test',
        'vendor' => 'openai',
        'display_name' => 'Trigger Test',
        'complexity_tier' => 'medium',
        'context_window_tokens' => 100_000,
        'max_output_tokens' => 8_000,
        'allowed_efforts' => ['none'],
        'default_effort' => 'none',
        'capabilities' => ['wire_protocol' => 'responses'],
        'pricing' => ['schema_version' => 2, 'currency' => 'USD', 'input_per_1m' => 1000, 'output_per_1m' => 2000],
        'is_active' => true,
        'sort_order' => 1,
    ]);

    expect(fn () => $this->db->insert(
        "INSERT INTO {$this->tbl('routing_policies')} (scope_key, purpose, complexity_tier, priority, model_id, input_mode, criteria)
         VALUES ('default', 'extraction', 'medium', 1, ?, 'text', '{\"min_pages\":10,\"max_pages\":5}'::jsonb)",
        [$model->id],
    ))->toThrow(QueryException::class, 'routing_policies_criteria_check');

    $policy = LlmRoutingPolicy::on('pgsql')->create([
        'scope_key' => 'default',
        'purpose' => 'extraction',
        'complexity_tier' => 'medium',
        'priority' => 1,
        'model_id' => $model->id,
        'input_mode' => 'text',
        'criteria' => ['min_pages' => 1, 'max_pages' => 10],
    ]);
    $policy->refresh();
    expect((int) $policy->revision)->toBe(1);
    $policy->priority = 2;
    $policy->save();
    $policy->refresh();
    expect((int) $policy->revision)->toBe(2);

    // 5. Attaching request_identity_guard to an unexpected table raises on mutation
    $pv = SchemaTables::prefix($this->db)->value();
    $this->db->unprepared("CREATE TABLE {$pv}unexpected_guard_target (id integer PRIMARY KEY)");
    $this->db->unprepared("CREATE TRIGGER unexpected_guard_trig BEFORE INSERT ON {$pv}unexpected_guard_target FOR EACH ROW EXECUTE FUNCTION {$pv}request_identity_guard()");
    expect(fn () => $this->db->insert("INSERT INTO {$pv}unexpected_guard_target (id) VALUES (1)"))
        ->toThrow(QueryException::class, 'unexpected table');
})->group('pg');

it('supports custom 5-char and 8-char table prefixes and idempotent ControLlmCatalogSeeder on PG17', function (): void {
    foreach (['cllm_', 'abcdefg_'] as $prefix) {
        $this->prepareIsolatedSchema($prefix);

        $tables = SchemaTables::tables($this->db);
        expect($tables)->toHaveCount(17);
        foreach ($tables as $noun => $tableName) {
            expect(str_starts_with($tableName, $prefix))->toBeTrue();
            $exists = $this->db->getSchemaBuilder()->hasTable($tableName);
            expect($exists)->toBeTrue("Expected table {$tableName} ({$noun}) to exist");
        }

        if ($prefix === 'abcdefg_') {
            // Explicitly named constraints must fit in 63 bytes. NOT NULL constraints (contype 'n',
            // catalogued since PostgreSQL 18) are named by the server, which truncates and
            // de-duplicates those names itself, and nothing refers to them by name.
            $truncatedConstraints = $this->db->select(
                "SELECT c.conname, t.relname
                 FROM pg_constraint c
                 JOIN pg_class t ON t.oid = c.conrelid
                 JOIN pg_namespace n ON n.oid = t.relnamespace
                 WHERE n.nspname = current_schema()
                   AND t.relname LIKE 'abcdefg\_%' ESCAPE '\'
                   AND c.contype <> 'n'
                   AND octet_length(c.conname) >= 63",
            );
            $truncatedIndexes = $this->db->select(
                "SELECT indexname, tablename
                 FROM pg_indexes
                 WHERE schemaname = current_schema()
                   AND tablename LIKE 'abcdefg\_%' ESCAPE '\'
                   AND octet_length(indexname) >= 63",
            );
            expect($truncatedConstraints)->toBe([])
                ->and($truncatedIndexes)->toBe([]);
        }

        (new ControLlmCatalogSeeder)->run();
        $firstProviders = Provider::on('pgsql')->count();
        $firstModels = LlmModel::on('pgsql')->count();

        // Second run must be strictly idempotent
        (new ControLlmCatalogSeeder)->run();
        expect(Provider::on('pgsql')->count())->toBe($firstProviders)
            ->and(LlmModel::on('pgsql')->count())->toBe($firstModels)
            ->and(LlmRoutingPolicy::on('pgsql')->count())->toBe(0);
    }
})->group('pg');
