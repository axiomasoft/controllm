<?php

declare(strict_types=1);

namespace ControLlm\ProxymaBridge\Tests\Unit;

use ControLlm\Application\Execution\ProviderOperationPlan;
use ControLlm\Application\Execution\ProviderWireRequest;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\PricingSnapshot;
use ControLlm\Domain\Dto\Requests\RequestIdentity;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Domain\Enums\ProviderTransportFailure;
use ControLlm\Errors\DispatchWindowExpiredException;
use ControLlm\Infrastructure\Time\Monotonic;
use ControLlm\ProxymaBridge\Billing\ProxymaOpenAiCostsTransport;
use ControLlm\ProxymaBridge\Plugins\ControLlmProxymaPlugin;
use ControLlm\ProxymaBridge\Policy\ProxymaPolicyFilter;
use ControLlm\ProxymaBridge\Proof\ProxymaDispatchProofVerifier;
use ControLlm\ProxymaBridge\Transport\ProxymaPreparedTransport;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Str;
use LogicException;
use Packman\Testkit\PackageTestCase;
use Proxyma\Contracts\Admission\ClaimActivationAuthority;
use Proxyma\Contracts\Execution\AttemptProofQueries;
use Proxyma\Contracts\Execution\OutboundClient;
use Proxyma\Contracts\Execution\PhysicalTransport;
use Proxyma\Domain\Catalog\EgressIdentity;
use Proxyma\Domain\Catalog\RouteKind;
use Proxyma\Domain\Execution\AttemptResult;
use Proxyma\Domain\Execution\AuthorizedWireRequest;
use Proxyma\Domain\Execution\AuthorizedWireSnapshot;
use Proxyma\Domain\Execution\BlockedReason;
use Proxyma\Domain\Execution\ClaimCandidate;
use Proxyma\Domain\Execution\CommitLatch;
use Proxyma\Domain\Execution\ContentHash;
use Proxyma\Domain\Execution\DecodedTextBody;
use Proxyma\Domain\Execution\DispatchWindowExpired;
use Proxyma\Domain\Execution\ExecutionBlocked;
use Proxyma\Domain\Execution\ExecutionContext;
use Proxyma\Domain\Execution\ExecutionResult;
use Proxyma\Domain\Execution\ExecutionSucceeded;
use Proxyma\Domain\Execution\OutboundRequest;
use Proxyma\Domain\Execution\OwnerRef;
use Proxyma\Domain\Execution\PreparedHeaders;
use Proxyma\Domain\Execution\RawResponseBody;
use Proxyma\Domain\Execution\RequestTimeoutPolicy;
use Proxyma\Domain\Execution\ResolvedUrl;
use Proxyma\Domain\Execution\ResponseDescriptor;
use Proxyma\Domain\Execution\SafeUrl;
use Proxyma\Domain\Execution\SealedWire;
use Proxyma\Domain\Execution\TransportFailure;
use Proxyma\Domain\Execution\TransportMetrics;
use Proxyma\Domain\Execution\Uuid;
use Proxyma\Domain\Execution\WireBody;
use Proxyma\Domain\Execution\WireRequest;
use Proxyma\Domain\Health\HealthEpochMap;
use Proxyma\Domain\Policy\BudgetConstraint;
use Proxyma\Domain\Policy\EffectivePolicy;
use Proxyma\Domain\Policy\SubjectChain;
use Proxyma\Domain\Policy\SubjectRef;
use Proxyma\Domain\Policy\TenantKey;
use RuntimeException;

abstract class ProxymaBridgeTestCase extends PackageTestCase {}

uses(ProxymaBridgeTestCase::class);

function makeBridgeWireRequest(string $physicalCallId): ProviderWireRequest
{
    $identity = new RequestIdentity(
        recipeHash: str_repeat('a', 64),
        inputHash: str_repeat('b', 64),
        purpose: OperationPurpose::Generate,
        semanticReaskOrdinal: 0,
        replayIntentId: (string) Str::uuid7(),
    );

    $context = new PinnedLlmContext(
        provider: 'openai',
        account: 'acct-1',
        apiVersion: '2025-01-01',
        model: 'gpt-5',
        routePolicyVersion: '1',
        options: [],
        thinking: [],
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
        boundEvidence: 'test',
        validUntil: '2099-01-01T00:00:00Z',
    );

    $plan = new ProviderOperationPlan($identity, $context, $pricing, 'corr-1');

    return new ProviderWireRequest(
        operation: $plan,
        method: 'POST',
        endpoint: 'https://api.openai.com/v1/responses',
        allowedOrigin: 'https://api.openai.com',
        body: ['model' => 'gpt-5', 'input' => 'hello'],
    );
}

function makeAuthorizedWireRequest(ProviderWireRequest $wire, string $physicalCallId, int $latestStartNs): AuthorizedWireRequest
{
    $operationId = Uuid::random();
    $attemptId = Uuid::fromString($physicalCallId);
    $permitId = Uuid::random();
    $body = WireBody::fromString((string) $wire->body);

    $proxyWire = new WireRequest(
        operationId: $operationId,
        physicalAttemptId: $attemptId,
        targetId: Uuid::random(),
        policyRevision: 1,
        method: $wire->method,
        url: new SafeUrl($wire->endpoint),
        timeouts: new RequestTimeoutPolicy(connectTimeoutMs: 2_000, readTimeoutMs: 5_000, totalTimeoutMs: 5_000, maxAttempts: 1),
        deadlineAt: new DateTimeImmutable('+5 minutes', new DateTimeZone('UTC')),
        headers: new PreparedHeaders(['content-type' => $wire->contentType ?? 'application/json']),
        body: $body,
    );

    $fingerprint = $proxyWire->fingerprint();
    $latch = new CommitLatch('sqlite', 'outer-unit', Monotonic::nanoseconds());
    $authority = new readonly class implements ClaimActivationAuthority
    {
        public function assertActivation(ClaimCandidate $candidate, AuthorizedWireSnapshot $snapshot): void {}

        public function assertOutsideTransaction(): void {}

        public function nowMonotonicNs(): int
        {
            return Monotonic::nanoseconds();
        }

        public function lateRefusal(ClaimCandidate $candidate): void {}

        public function preparedWire(ClaimCandidate $candidate): ?SealedWire
        {
            return null;
        }
    };

    $candidate = $latch->issueCandidate(
        permitId: $permitId,
        operationId: $operationId,
        physicalAttemptId: $attemptId,
        wireFingerprint: $fingerprint,
        authorizedAt: new DateTimeImmutable('-1 second'),
        expiresAt: new DateTimeImmutable('+1 minute'),
        currentTransactionLevel: 1,
        activationAuthority: $authority,
    );
    $latch->markOutermostCommitted(0);

    $snapshot = new AuthorizedWireSnapshot(
        permitId: $permitId,
        routeId: Uuid::random(),
        routeKind: RouteKind::Direct,
        endpointId: null,
        credentialVersion: 1,
        verifiedDestination: new ResolvedUrl($proxyWire->url, '93.184.216.34'),
        egress: EgressIdentity::explicit('direct'),
        origin: $proxyWire->url->origin,
        interpretationPolicyKey: 'default',
        healthEpochs: new HealthEpochMap([]),
        owner: new OwnerRef(TenantKey::system(), 'worker', 'unit-test', str_repeat('t', 32)),
        fullFingerprint: $fingerprint,
        latestStartMonotonicNs: $latestStartNs,
    );

    return AuthorizedWireRequest::activate(
        candidate: $candidate,
        latch: $latch,
        currentTransactionLevel: 0,
        wire: $proxyWire,
        snapshot: $snapshot,
    );
}

it('verifies dispatch refusal via AttemptProofQueries and fails closed on errors', function (): void {
    $tenant = TenantKey::system();
    $opId = Uuid::random();
    $attemptId = Uuid::random();
    $permitId = Uuid::random();

    $proofs = new class implements AttemptProofQueries
    {
        public bool $throw = false;

        public function isDispatchRefusedNotSent(TenantKey $tenant, Uuid $operationId, Uuid $physicalAttemptId): bool
        {
            if ($this->throw) {
                throw new RuntimeException('DB connection lost');
            }

            return true;
        }

        public function hasAuthorizedAttempt(TenantKey $tenant, Uuid $physicalAttemptId): bool
        {
            if ($this->throw) {
                throw new RuntimeException('DB connection lost');
            }

            return true;
        }

        public function isPermitReservedUnclaimed(TenantKey $tenant, Uuid $permitId): bool
        {
            if ($this->throw) {
                throw new RuntimeException('DB connection lost');
            }

            return true;
        }
    };

    $verifier = new ProxymaDispatchProofVerifier($proofs);
    expect($verifier->isDispatchRefusedNotSent($tenant, $opId, $attemptId))->toBeTrue()
        ->and($verifier->hasAuthorizedAttempt($tenant, $attemptId))->toBeTrue()
        ->and($verifier->isPermitReservedUnclaimed($tenant, $permitId))->toBeTrue();

    $proofs->throw = true;
    expect($verifier->isDispatchRefusedNotSent($tenant, $opId, $attemptId))->toBeFalse()
        ->and($verifier->hasAuthorizedAttempt($tenant, $attemptId))->toBeFalse()
        ->and($verifier->isPermitReservedUnclaimed($tenant, $permitId))->toBeFalse();
});

it('filters probe budgets from Proxyma EffectivePolicy', function (): void {
    $tenant = TenantKey::system();
    $chain = new SubjectChain(new SubjectRef($tenant, 'provider', 'openai'));
    $probeBudget = new BudgetConstraint('probe:openai', 5, 1);
    $userBudget = new BudgetConstraint('tenant:default', 100, 10);

    $policy = new EffectivePolicy(
        tenantKey: $tenant,
        subjectChain: $chain,
        targetId: Uuid::random(),
        destinationPolicyKey: 'openai',
        trafficKey: 'provider',
        routeProfileId: null,
        routeProfileKey: null,
        routeProfileRevision: null,
        allowedProfileKeys: null,
        timeouts: new RequestTimeoutPolicy(connectTimeoutMs: 2_000, readTimeoutMs: 5_000, totalTimeoutMs: 5_000),
        retryDelaysDisabled: false,
        allowDirectRoute: true,
        strategyKey: 'default',
        outcomePolicyKey: 'default',
        deniedRoutes: [],
        allowedDestinations: null,
        budgets: [$probeBudget, $userBudget],
        values: [],
        disabledSettings: [],
        layerRevisions: ['default' => 1],
        appliedLayers: ['default'],
        explanations: [],
        effectiveRevision: 1,
        policyHash: ContentHash::of('policy'),
    );

    $filtered = ProxymaPolicyFilter::withoutProbeBudgets($policy);
    expect($filtered->budgets)->toHaveCount(1)
        ->and($filtered->budgets)->toHaveKey('tenant:default')
        ->and($filtered->budgets)->not->toHaveKey('probe:openai');

    $unchanged = ProxymaPolicyFilter::withoutProbeBudgets($filtered);
    expect($unchanged)->toBe($filtered);
});

it('enforces single-use, maps outcomes, and propagates provedNotSent on DispatchWindowExpiredException', function (): void {
    $physicalCallId = (string) Str::uuid7();
    $wire = makeBridgeWireRequest($physicalCallId);
    $futureNs = Monotonic::nanoseconds() + 60_000_000_000;
    $authorized = makeAuthorizedWireRequest($wire, $physicalCallId, $futureNs);

    $sink = new class implements PhysicalTransport
    {
        public ?AttemptResult $nextResult = null;

        public ?LogicException $failure = null;

        public function sendOnce(AuthorizedWireRequest $request): AttemptResult
        {
            if ($this->failure !== null) {
                throw $this->failure;
            }

            return $this->nextResult ?? AttemptResult::delivered(
                new ResponseDescriptor(
                    statusCode: 200,
                    headers: ['content-type' => ['application/json']],
                    body: new RawResponseBody('{"ok":true}'),
                    wireBytes: 11,
                    decodedBytes: 11,
                ),
                new TransportMetrics(dnsLookupMs: 1, connectMs: 2, tlsHandshakeMs: 3, firstByteMs: 10, totalMs: 15),
            );
        }
    };

    $transport = new ProxymaPreparedTransport(
        request: $authorized,
        expected: $wire,
        physicalCallId: $physicalCallId,
        latestStartNs: $futureNs,
        sink: $sink,
        canStart: static fn (): bool => true,
        connection: 'sqlite',
    );

    $outcome = $transport->sendOnce($wire);
    expect($outcome->status)->toBe(200)
        ->and($outcome->body())->toBe('{"ok":true}')
        ->and($outcome->responseHeadReceived)->toBeTrue()
        ->and($outcome->transportAttachment)->toBeInstanceOf(AttemptResult::class)
        ->and(fn () => $transport->sendOnce($wire))->toThrow(LogicException::class);

    // Pre-send window expired with proof
    $proofs = new class implements AttemptProofQueries
    {
        public function isDispatchRefusedNotSent(TenantKey $tenant, Uuid $operationId, Uuid $physicalAttemptId): bool
        {
            return true;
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

    $authorized2 = makeAuthorizedWireRequest($wire, $physicalCallId, $futureNs);
    $sink->failure = new DispatchWindowExpired('late');
    $expiredTransport = new ProxymaPreparedTransport(
        request: $authorized2,
        expected: $wire,
        physicalCallId: $physicalCallId,
        latestStartNs: $futureNs,
        sink: $sink,
        canStart: static fn (): bool => true,
        proofVerifier: new ProxymaDispatchProofVerifier($proofs),
        connection: 'sqlite',
    );

    try {
        $expiredTransport->sendOnce($wire);
        test()->fail('Expected DispatchWindowExpiredException');
    } catch (DispatchWindowExpiredException $e) {
        expect($e->provedNotSent)->toBeTrue()
            ->and($e->transportAttemptId)->toBe($physicalCallId);
    }

    $unproved = new ProxymaPreparedTransport(
        makeAuthorizedWireRequest($wire, $physicalCallId, $futureNs), $wire, $physicalCallId,
        $futureNs, $sink, static fn (): bool => true, connection: 'sqlite',
    );
    try {
        $unproved->sendOnce($wire);
        test()->fail('Expected unproved expiry');
    } catch (DispatchWindowExpiredException $e) {
        expect($e->provedNotSent)->toBeFalse()
            ->and($e->getPrevious())->toBe($sink->failure);
    }

    $sink->failure = new LogicException('Authorized wire capability expired before physical send.');
    $unrelated = new ProxymaPreparedTransport(
        makeAuthorizedWireRequest($wire, $physicalCallId, $futureNs), $wire, $physicalCallId,
        $futureNs, $sink, static fn (): bool => true, new ProxymaDispatchProofVerifier($proofs), connection: 'sqlite',
    );
    expect(fn () => $unrelated->sendOnce($wire))->toThrow($sink->failure);

    // Cancelled without metrics maps to Deadline + cancelledBeforeDispatch = true -> hasPositivePreSendProof() = true (S-2)
    $authorized3 = makeAuthorizedWireRequest($wire, $physicalCallId, $futureNs);
    $sink->failure = null;
    $sink->nextResult = AttemptResult::failed(TransportFailure::Cancelled);
    $cancelledTransport = new ProxymaPreparedTransport(
        request: $authorized3,
        expected: $wire,
        physicalCallId: $physicalCallId,
        latestStartNs: $futureNs,
        sink: $sink,
        canStart: static fn (): bool => true,
        connection: 'sqlite',
    );
    $cancelledOutcome = $cancelledTransport->sendOnce($wire);
    expect($cancelledOutcome->failure)->toBe(ProviderTransportFailure::Deadline)
        ->and($cancelledOutcome->cancelledBeforeDispatch)->toBeTrue()
        ->and($cancelledOutcome->hasPositivePreSendProof())->toBeTrue();

    // Cancelled WITH metrics must fail closed on pre-send proof (S-2)
    $authorized4 = makeAuthorizedWireRequest($wire, $physicalCallId, $futureNs);
    $sink->nextResult = AttemptResult::failed(
        failure: TransportFailure::Cancelled,
        metrics: new TransportMetrics(dnsLookupMs: 1, connectMs: 2, tlsHandshakeMs: 3, firstByteMs: 0, totalMs: 5),
    );
    $cancelledAfterMetricsTransport = new ProxymaPreparedTransport(
        request: $authorized4,
        expected: $wire,
        physicalCallId: $physicalCallId,
        latestStartNs: $futureNs,
        sink: $sink,
        canStart: static fn (): bool => true,
        connection: 'sqlite',
    );
    $cancelledAfterMetricsOutcome = $cancelledAfterMetricsTransport->sendOnce($wire);
    expect($cancelledAfterMetricsOutcome->failure)->toBe(ProviderTransportFailure::Deadline)
        ->and($cancelledAfterMetricsOutcome->cancelledBeforeDispatch)->toBeFalse()
        ->and($cancelledAfterMetricsOutcome->hasPositivePreSendProof())->toBeFalse();
});

it('routes OpenAI costs requests through OutboundClient', function (): void {
    $client = new class implements OutboundClient
    {
        public bool $block = false;

        public function execute(OutboundRequest $request, ExecutionContext $context): ExecutionResult
        {
            if ($this->block) {
                return new ExecutionBlocked(BlockedReason::UrlPolicyDenied);
            }

            return new ExecutionSucceeded(
                response: new ResponseDescriptor(
                    statusCode: 200,
                    headers: ['content-type' => ['application/json']],
                    body: new DecodedTextBody('{"data":[]}'),
                    wireBytes: 11,
                    decodedBytes: 11,
                ),
                attemptIds: [Uuid::random()],
            );
        }
    };

    $costs = new ProxymaOpenAiCostsTransport($client);
    $res = $costs->get('https://api.openai.com', 'https://api.openai.com/v1/organization/costs', 'sk-admin', 10);
    expect($res)->toBe(['status' => 200, 'body' => '{"data":[]}']);

    $client->block = true;
    expect(fn () => $costs->get('https://api.openai.com', 'https://api.openai.com/v1/organization/costs', 'sk-admin', 10))
        ->toThrow(RuntimeException::class);
});

it('exposes valid ControLlmProxymaPlugin manifest', function (): void {
    $plugin = new ControLlmProxymaPlugin;
    $manifest = $plugin->manifest();

    expect($manifest->id)->toBe('axiomasoft.controllm-proxyma')
        ->and($manifest->requires)->toBe(['axiomasoft.controllm', 'axiomasoft.proxyma']);
});
