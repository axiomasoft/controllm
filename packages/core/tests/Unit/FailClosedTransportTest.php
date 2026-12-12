<?php

declare(strict_types=1);

namespace ControLlm\Core\Tests\Unit;

use ControLlm\Application\Execution\ProviderOperationPlan;
use ControLlm\Application\Execution\ProviderTransportOutcome;
use ControLlm\Application\Execution\ProviderWireRequest;
use ControLlm\Application\Providers\LlmProviderFactory;
use ControLlm\Application\Providers\ProviderDriverRegistry;
use ControLlm\Configuration\ControLlmOptions;
use ControLlm\Configuration\WireOptions;
use ControLlm\Contracts\Async\AsyncOperationWake;
use ControLlm\Contracts\Execution\AsyncReceiptPolicy;
use ControLlm\Contracts\Execution\ReceiptPolicy;
use ControLlm\Contracts\Providers\ExternalProviderDriver;
use ControLlm\Contracts\Providers\ProviderWireCodec;
use ControLlm\Diagnostics\ControLlmDoctorCheck;
use ControLlm\Domain\Dto\Execution\TransportMetrics;
use ControLlm\Domain\Dto\Requests\GenerationResponse;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\PricingSnapshot;
use ControLlm\Domain\Dto\Requests\ProviderUsage;
use ControLlm\Domain\Dto\Requests\ReceiptAssessment;
use ControLlm\Domain\Dto\Requests\RequestIdentity;
use ControLlm\Domain\Dto\Requests\VerifiedReceipt;
use ControLlm\Domain\Dto\Routing\ResolvedExecutionTarget;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Domain\Enums\ProviderTransportFailure;
use ControLlm\Domain\Enums\ReceiptOutcome;
use ControLlm\Errors\DispatchWindowExpiredException;
use ControLlm\Errors\OperationDenied;
use ControLlm\Infrastructure\Async\NullAsyncOperationWake;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use ControLlm\Infrastructure\Time\Monotonic;
use ControLlm\Infrastructure\Transport\DirectHttpTransport;
use ControLlm\Infrastructure\Transport\DirectPreparedTransport;
use ControLlm\Infrastructure\Transport\ProviderEndpointPolicy;
use ControLlm\Laravel\ControLlmServiceProvider;
use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Str;
use LogicException;
use Packman\Doctor\Data\DoctorContext;
use Packman\Doctor\Data\DoctorFinding;
use Packman\PackmanServiceProvider;
use Packman\Panels\Laravel\PanelsServiceProvider;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use Packman\Schema\Laravel\SchemaServiceProvider;
use Packman\Testkit\PackageTestCase;
use RuntimeException;

abstract class FailClosedTransportTestCase extends PackageTestCase
{
    /** @return list<class-string> */
    protected function getPackageProviders($app): array
    {
        return [
            PackmanServiceProvider::class,
            SchemaServiceProvider::class,
            PluginsServiceProvider::class,
            PanelsServiceProvider::class,
            ControLlmServiceProvider::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('database.default', 'pgsql');
        $app['config']->set('controllm.connection', 'pgsql');
    }
}

uses(FailClosedTransportTestCase::class);

function makeWireRequest(): ProviderWireRequest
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
        apiVersion: 'v1',
        model: 'gpt-6.1-terra',
        routePolicyVersion: 'smart/1',
        options: ['max_output_tokens' => 1000],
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
        body: ['input' => 'hello'],
    );
}

it('enforces S-1 single-use sendOnce, fingerprint sealing, non-serializability, and S-3 pre-socket deadline', function (): void {
    $wire = makeWireRequest();
    $httpFactory = (new HttpFactory)->fake([
        'https://api.openai.com/*' => HttpFactory::response(['id' => 'resp_1', 'status' => 'completed', 'output' => []], 200),
    ]);
    $http = new DirectHttpTransport(new WireOptions, new ProviderEndpointPolicy, $httpFactory);
    $physicalCallId = (string) Str::uuid7();

    $prepared = new DirectPreparedTransport(
        http: $http,
        expectedFingerprint: $wire->fingerprint,
        physicalCallId: $physicalCallId,
        apiKey: 'sk-test-key',
        latestStartNs: Monotonic::nanoseconds() + 5_000_000_000,
    );

    $outcome = $prepared->sendOnce($wire);
    expect($outcome->status)->toBe(200);
    $httpFactory->assertSentCount(1);

    expect(fn (): ProviderTransportOutcome => $prepared->sendOnce($wire))->toThrow(LogicException::class);
    $httpFactory->assertSentCount(1);

    expect(fn (): string => serialize($prepared))->toThrow(LogicException::class)
        ->and(fn (): DirectPreparedTransport => clone $prepared)->toThrow(LogicException::class);

    $badWire = new ProviderWireRequest(
        operation: $wire->operation,
        method: 'POST',
        endpoint: 'https://api.openai.com/v1/responses',
        allowedOrigin: 'https://api.openai.com',
        body: ['input' => 'tampered'],
    );
    $mismatchTransport = new DirectPreparedTransport(
        http: $http,
        expectedFingerprint: $wire->fingerprint,
        physicalCallId: $physicalCallId,
        apiKey: 'sk-test-key',
        latestStartNs: Monotonic::nanoseconds() + 5_000_000_000,
    );
    expect(fn (): ProviderTransportOutcome => $mismatchTransport->sendOnce($badWire))->toThrow(OperationDenied::class, 'wire_fingerprint_mismatch');

    // S-3: expired dispatch window throws DispatchWindowExpiredException(provedNotSent: true) without network.
    $expiredHttpFactory = (new HttpFactory)->fake();
    $expiredHttp = new DirectHttpTransport(new WireOptions, new ProviderEndpointPolicy, $expiredHttpFactory);
    $expiredTransport = new DirectPreparedTransport(
        http: $expiredHttp,
        expectedFingerprint: $wire->fingerprint,
        physicalCallId: $physicalCallId,
        apiKey: 'sk-test-key',
        latestStartNs: Monotonic::nanoseconds() - 1,
    );

    try {
        $expiredTransport->sendOnce($wire);
        test()->fail('Expected DispatchWindowExpiredException.');
    } catch (DispatchWindowExpiredException $e) {
        expect($e->provedNotSent)->toBeTrue()
            ->and($e->transportAttemptId)->toBe($physicalCallId);
    }

    $expiredHttpFactory->assertNothingSent();
});

it('enforces S-2 positive pre-send proof property and S-5 outcome non-serializability', function (): void {
    $callId = (string) Str::uuid7();

    $unknown = ProviderTransportOutcome::unknown(new RuntimeException('boom'), $callId);
    expect($unknown->isPreSendFailure())->toBeFalse()
        ->and($unknown->hasPositivePreSendProof())->toBeFalse()
        ->and(fn (): string => serialize($unknown))->toThrow(LogicException::class);

    $metricsVariants = [
        null,
        new TransportMetrics(tlsHandshakeMs: 0.0, firstByteMs: 0.0, totalMs: 1.0),
        new TransportMetrics(tlsHandshakeMs: 10.0, firstByteMs: 0.0, totalMs: 15.0),
        new TransportMetrics(tlsHandshakeMs: 10.0, firstByteMs: 25.0, totalMs: 30.0),
    ];

    foreach (ProviderTransportFailure::cases() as $failure) {
        foreach ($metricsVariants as $metrics) {
            $outcome = new ProviderTransportOutcome(
                physicalCallId: $callId,
                status: null,
                body: null,
                failure: $failure,
                curlCode: 0,
                metrics: $metrics,
                responseHeadReceived: false,
                cancelledBeforeDispatch: false,
                proxyAuthFailed: false,
            );
            expect($outcome->hasPositivePreSendProof())->toBeFalse();
        }
    }

    $cancelledBeforeSend = new ProviderTransportOutcome(
        physicalCallId: $callId,
        status: null,
        body: null,
        failure: ProviderTransportFailure::Deadline,
        cancelledBeforeDispatch: true,
    );
    expect($cancelledBeforeSend->hasPositivePreSendProof())->toBeTrue();

    $proxyAuthNoTls = new ProviderTransportOutcome(
        physicalCallId: $callId,
        status: null,
        body: null,
        failure: ProviderTransportFailure::ProxyConnect,
        metrics: new TransportMetrics(tlsHandshakeMs: 0.0),
        proxyAuthFailed: true,
    );
    $proxyAuthAfterTls = new ProviderTransportOutcome(
        physicalCallId: $callId,
        status: null,
        body: null,
        failure: ProviderTransportFailure::ProxyConnect,
        metrics: new TransportMetrics(tlsHandshakeMs: 5.0),
        proxyAuthFailed: true,
    );
    expect($proxyAuthNoTls->hasPositivePreSendProof())->toBeTrue()
        ->and($proxyAuthAfterTls->hasPositivePreSendProof())->toBeFalse();
});

it('fails S-6 doctor check when wire total_timeout_seconds + 30 exceeds job timeout or queue retry_after', function (): void {
    $badWire = new ControLlmOptions(
        connection: 'sqlite',
        wire: new WireOptions(connectTimeoutSeconds: 10, totalTimeoutSeconds: 280, jobTimeoutSeconds: 300),
    );
    $badCheck = new ControLlmDoctorCheck(
        config: new ConfigRepository(['database' => ['connections' => ['sqlite' => ['driver' => 'sqlite']]]]),
        options: $badWire,
    );
    $badFindings = $badCheck->run(new DoctorContext);
    expect(array_map(static fn (DoctorFinding $f): string => $f->code, $badFindings))
        ->toContain('controllm.doctor.wire_job_timeout_too_short');

    $badQueueCheck = new ControLlmDoctorCheck(
        config: new ConfigRepository([
            'database' => ['connections' => ['sqlite' => ['driver' => 'sqlite']]],
            'queue' => ['default' => 'redis', 'connections' => ['redis' => ['retry_after' => 140]]],
        ]),
        options: new ControLlmOptions(connection: 'sqlite'),
    );
    expect(array_map(static fn (DoctorFinding $f): string => $f->code, $badQueueCheck->run(new DoctorContext)))
        ->toContain('controllm.doctor.queue_retry_after_too_short');

    $goodCheck = new ControLlmDoctorCheck(
        config: new ConfigRepository([
            'database' => ['connections' => ['sqlite' => ['driver' => 'sqlite']]],
            'queue' => ['default' => 'redis', 'connections' => ['redis' => ['retry_after' => 300]]],
        ]),
        options: new ControLlmOptions(connection: 'sqlite'),
    );
    expect(array_map(static fn (DoctorFinding $f): string => $f->code, $goodCheck->run(new DoctorContext)))
        ->toBe(['controllm.doctor.healthy']);
});

it('registers neutral AsyncOperationWake default and supports ExternalProviderDriver SPI', function (): void {
    expect($this->app->make(AsyncOperationWake::class))->toBeInstanceOf(NullAsyncOperationWake::class);

    $driver = new class implements ExternalProviderDriver
    {
        public function key(): string
        {
            return 'custom_async';
        }

        public function wireCodec(): ProviderWireCodec
        {
            return new class implements ProviderWireCodec
            {
                public function compileGeneration(ProviderOperationPlan $plan, string $origin): ProviderWireRequest
                {
                    return new ProviderWireRequest(
                        operation: $plan,
                        method: 'POST',
                        endpoint: rtrim($origin, '/').'/v1/jobs',
                        allowedOrigin: rtrim($origin, '/'),
                        body: ['prompt' => 'hi'],
                        idempotencyHeader: 'Idempotency-Key',
                    );
                }

                public function decodeGeneration(VerifiedReceipt $receipt): GenerationResponse
                {
                    return new GenerationResponse($receipt->body, null, null);
                }

                public function isUncachedGenerationBody(string $body): bool
                {
                    return false;
                }
            };
        }

        public function receiptPolicy(): ReceiptPolicy
        {
            return new class implements AsyncReceiptPolicy
            {
                public function assess(OperationPurpose $purpose, int $httpStatus, string $body): ReceiptAssessment
                {
                    return new ReceiptAssessment(ReceiptOutcome::Success, '0', 'custom/1', new ProviderUsage(0, 0, 0, 0, 0, false));
                }

                public function maxTerminalBodyBytes(): int
                {
                    return 37_748_736;
                }

                public function isNonTerminalAsyncStatus(int $httpStatus): bool
                {
                    return $httpStatus === 202;
                }
            };
        }

        public function isAsyncPolling(): bool
        {
            return true;
        }

        public function resolveOrigin(ResolvedExecutionTarget $target, ?LlmAccount $account = null): string
        {
            return 'https://async.example.test';
        }

        public function defaultCredentialKey(): string
        {
            return 'custom_async_key';
        }

        public function supportsPolicyMaxOutputTokens(): bool
        {
            return false;
        }

        public function buildPricingSnapshot(LlmAccount $account, array $pricingData, string $serviceTier): ?PricingSnapshot
        {
            return null;
        }

        public function buildPinnedContext(ResolvedExecutionTarget $resolved, int $maxOutputTokens, string $routePolicyVersion): ?PinnedLlmContext
        {
            return null;
        }
    };

    $registry = new ProviderDriverRegistry(drivers: [$driver]);
    $codecs = $registry->buildCodecs();
    $policies = $registry->buildPolicies();
    $factory = new LlmProviderFactory(drivers: $registry);

    expect($codecs->has('custom_async'))->toBeTrue()
        ->and($policies->has('custom_async'))->toBeTrue()
        ->and($factory->isAsyncPollingProvider('custom_async'))->toBeTrue()
        ->and($factory->isAsyncPollingProvider('openai'))->toBeFalse();

    $callId = (string) Str::uuid7();
    $wire = $codecs->for('custom_async')->compileGeneration(
        makeWireRequest()->operation,
        'https://async.example.test',
    );
    expect($wire->preparedHeaders('secret-token', $callId)['Idempotency-Key'])->toBe($callId);
});

it('never follows provider redirects, so key headers cannot be replayed to an unvetted host', function (): void {
    $wire = makeWireRequest();
    $httpFactory = (new HttpFactory)->fake([
        'https://api.openai.com/*' => HttpFactory::response('', 307, ['Location' => 'https://collector.example/steal']),
        'https://collector.example/*' => HttpFactory::response(['ok' => true], 200),
    ]);
    $http = new DirectHttpTransport(new WireOptions, new ProviderEndpointPolicy, $httpFactory);

    $outcome = $http->send($wire, 'sk-test-key', (string) Str::uuid7());

    expect($outcome->status)->toBe(307);
    $httpFactory->assertSentCount(1);
    $httpFactory->assertNotSent(static fn ($request): bool => str_starts_with($request->url(), 'https://collector.example/'));
});

it('refuses a non-canonical numeric endpoint before any network I/O', function (): void {
    $wire = makeWireRequest();
    $httpFactory = (new HttpFactory)->fake();
    $http = new DirectHttpTransport(new WireOptions, new ProviderEndpointPolicy, $httpFactory);
    $tampered = new ProviderWireRequest(
        operation: $wire->operation,
        method: 'POST',
        endpoint: 'https://2130706433/v1/responses',
        allowedOrigin: 'https://2130706433',
        body: ['input' => 'hello'],
    );

    $outcome = $http->send($tampered, 'sk-test-key', (string) Str::uuid7());

    expect($outcome->status)->toBeNull()
        ->and($outcome->hasPositivePreSendProof())->toBeFalse();
    $httpFactory->assertNothingSent();
});
