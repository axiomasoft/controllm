<?php

declare(strict_types=1);

namespace ControLlm\ProxymaBridge\Tests\Integration;

use ControLlm\Application\Execution\ProviderOperationPlan;
use ControLlm\Application\Execution\ProviderTransportOutcome;
use ControLlm\Application\Execution\ProviderWireRequest;
use ControLlm\Configuration\ControLlmOptions;
use ControLlm\Core\Tests\Support\PgCatalogTestCase;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\PricingSnapshot;
use ControLlm\Domain\Dto\Requests\RequestIdentity;
use ControLlm\Domain\Enums\AuthHeaderScheme;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Domain\Enums\ProviderTransportFailure;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use ControLlm\Infrastructure\Eloquent\Provider;
use ControLlm\ProxymaBridge\Contracts\ProxymaSendLockCoordinator;
use ControLlm\ProxymaBridge\Proof\ProxymaDispatchProofVerifier;
use ControLlm\ProxymaBridge\Transport\ProxymaSendGate;
use Illuminate\Support\Str;
use Proxyma\Contracts\Execution\AttemptProofQueries;
use Proxyma\Contracts\Execution\Completion;
use Proxyma\Contracts\Execution\PhysicalTransport;
use Proxyma\Domain\Execution\AttemptResult;
use Proxyma\Domain\Execution\AuthorizedWireRequest;
use Proxyma\Domain\Execution\ContentHash;
use Proxyma\Domain\Execution\ExecutionDeferred;
use Proxyma\Domain\Execution\LateReceiptClaim;
use Proxyma\Domain\Execution\LateReceiptOutcome;
use Proxyma\Domain\Execution\LateReceiptResult;
use Proxyma\Domain\Execution\RawResponseBody;
use Proxyma\Domain\Execution\ResponseDescriptor;
use Proxyma\Domain\Execution\TransportFailure;
use Proxyma\Domain\Execution\Uuid;
use Proxyma\Domain\Policy\TenantKey;

uses(PgCatalogTestCase::class);

it('enforces S-5 fail-closed unknown recording when AttemptResult is absent from transportAttachment', function (): void {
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
    $catalogAccount = LlmAccount::on('pgsql')->create([
        'provider_id' => $provider->id,
        'execution_via' => 'direct_api',
        'label' => 'openai-bridge-s5',
        'credential_key' => 'test_direct_key',
        'budget_account_id' => 'acct-bridge-s5',
        'billing_mode' => 'metered_api',
        'billing_tier' => 'paid_standard',
        'status' => 'active',
        'is_available_remote' => true,
        'locally_enabled' => true,
    ]);

    $finance = $this->financeRepo();
    $requests = $this->requestRepo();
    $finance->configureAccount('acct-bridge-s5', 'USD', 2, '100.00000000', 'test', 'bridge s5');
    $periodId = $finance->openPeriod('acct-bridge-s5', 'USD', '2026-01-01T00:00:00+00:00', '2030-01-01T00:00:00+00:00', '100.00000000');

    $plan = new ProviderOperationPlan(
        identity: new RequestIdentity(str_repeat('1', 64), str_repeat('2', 64), OperationPurpose::Generate, 0, (string) Str::uuid7()),
        context: new PinnedLlmContext('openai', 'acct-bridge-s5', 'v1', 'gpt-6-luna', 'smart/1', ['max_output_tokens' => 500], [], $catalogAccount->id),
        pricing: new PricingSnapshot('USD', 'catalog/2', OperationPurpose::Generate, 500, 500, 0, true, 1000, 2000, 0, 0, 0, 0, 0, 'test', '2030-01-01T00:00:00+00:00'),
        consumerCorrelationId: 'corr-bridge-s5',
    );
    $wire = new ProviderWireRequest($plan, 'POST', 'https://api.openai.com/v1/responses', 'https://api.openai.com', ['input' => 's5'], authScheme: AuthHeaderScheme::Bearer);
    $auth = $this->db->transaction(fn () => $requests->authorize($plan, (string) Str::uuid(), 1, $periodId, wire: $wire));

    /** @var list<array{result: AttemptResult, digest: ?ContentHash}> $recorded */
    $recorded = [];
    $completion = new class($recorded) implements Completion
    {
        /** @param list<array{result: AttemptResult, digest: ?ContentHash}> $recorded */
        public function __construct(private array &$recorded) {}

        public function record(Uuid $operationId, Uuid $physicalAttemptId, AttemptResult $result, ?ContentHash $receiptDigest = null): ?ExecutionDeferred
        {
            $this->recorded[] = ['result' => $result, 'digest' => $receiptDigest];

            return null;
        }

        public function recordLateReceipt(LateReceiptClaim $receipt): LateReceiptResult
        {
            return new LateReceiptResult(LateReceiptOutcome::Completed, $receipt->operationId, false, false);
        }
    };

    $transport = new class implements PhysicalTransport
    {
        public function sendOnce(AuthorizedWireRequest $request): AttemptResult
        {
            return AttemptResult::failed(TransportFailure::Cancelled);
        }
    };
    $proofs = new class implements AttemptProofQueries
    {
        public function isDispatchRefusedNotSent(TenantKey $tenant, Uuid $operationId, Uuid $physicalAttemptId): bool
        {
            return false;
        }

        public function hasAuthorizedAttempt(TenantKey $tenant, Uuid $physicalAttemptId): bool
        {
            return false;
        }

        public function isPermitReservedUnclaimed(TenantKey $tenant, Uuid $permitId): bool
        {
            return false;
        }
    };
    $lockCoordinator = new class implements ProxymaSendLockCoordinator
    {
        public function runJointClaimTransaction(string $physicalCallId, \Closure $callback): mixed
        {
            return $callback();
        }
    };

    $gate = new ProxymaSendGate(
        requests: $requests,
        completion: $completion,
        physicalTransport: $transport,
        proofVerifier: new ProxymaDispatchProofVerifier($proofs),
        lockCoordinator: $lockCoordinator,
        options: new ControLlmOptions(connection: 'pgsql'),
    );

    // 1. Even if outcome has Deadline + cancelledBeforeDispatch=true, missing AttemptResult MUST record fail-closed Protocol (never Cancelled).
    $gate->recordTransportOutcome($auth->physicalCallId, new ProviderTransportOutcome(
        physicalCallId: $auth->physicalCallId,
        status: null,
        body: null,
        failure: ProviderTransportFailure::Deadline,
        cancelledBeforeDispatch: true,
        transportAttachment: null,
    ));

    // 2. Unknown throwable outcome also records fail-closed Protocol.
    $gate->recordTransportOutcome(
        $auth->physicalCallId,
        ProviderTransportOutcome::unknown(new \RuntimeException('socket crash'), $auth->physicalCallId),
    );

    // 3. Valid AttemptResult attachment is forwarded intact with receipt digest.
    $attached = AttemptResult::delivered(new ResponseDescriptor(
        statusCode: 200,
        headers: ['content-type' => ['application/json']],
        body: new RawResponseBody('{"ok":true}'),
        wireBytes: 11,
        decodedBytes: 11,
    ));
    $gate->recordTransportOutcome($auth->physicalCallId, new ProviderTransportOutcome(
        physicalCallId: $auth->physicalCallId,
        status: 200,
        body: '{"ok":true}',
        failure: null,
        transportAttachment: $attached,
    ));

    expect($recorded)->toHaveCount(3)
        ->and($recorded[0]['result']->failure)->toBe(TransportFailure::Protocol)
        ->and($recorded[0]['digest'])->toBeNull()
        ->and($recorded[1]['result']->failure)->toBe(TransportFailure::Protocol)
        ->and($recorded[1]['digest'])->toBeNull()
        ->and($recorded[2]['result'])->toBe($attached)
        ->and($recorded[2]['digest']?->hex)->toBe(ContentHash::of('{"ok":true}')->hex);
})->group('pg');
