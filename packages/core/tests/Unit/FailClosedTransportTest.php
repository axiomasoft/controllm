<?php

declare(strict_types=1);

namespace ControLlm\Core\Tests\Unit;

use Carbon\CarbonImmutable;
use ControLlm\Application\Execution\ProviderOperationPlan;
use ControLlm\Application\Execution\ProviderTransportOutcome;
use ControLlm\Application\Execution\ProviderWireRequest;
use ControLlm\Configuration\ControLlmOptions;
use ControLlm\Configuration\WireOptions;
use ControLlm\Contracts\AgentHub\AsyncOperationWake;
use ControLlm\Diagnostics\ControLlmDoctorCheck;
use ControLlm\Domain\Dto\Execution\TransportMetrics;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\PricingSnapshot;
use ControLlm\Domain\Dto\Requests\RequestIdentity;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Domain\Enums\ProviderTransportFailure;
use ControLlm\Errors\DispatchWindowExpiredException;
use ControLlm\Errors\OperationDenied;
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
use Packman\PackmanServiceProvider;
use Packman\Panels\Laravel\PanelsServiceProvider;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use Packman\Schema\Laravel\SchemaServiceProvider;
use Packman\Testkit\PackageTestCase;
use RuntimeException;

abstract class FailClosedTransportTestCase extends PackageTestCase
{
    protected bool $enableWebhookRoute = false;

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
        $app['config']->set('controllm.agenthub.webhook_route_enabled', $this->enableWebhookRoute);
        $app['config']->set('controllm.agenthub.webhook_secret', 'test-webhook-secret-value');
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

    expect(fn () => $prepared->sendOnce($wire))->toThrow(LogicException::class);
    $httpFactory->assertSentCount(1);

    expect(fn () => serialize($prepared))->toThrow(LogicException::class)
        ->and(fn () => clone $prepared)->toThrow(LogicException::class);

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
    expect(fn () => $mismatchTransport->sendOnce($badWire))->toThrow(OperationDenied::class, 'wire_fingerprint_mismatch');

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
        ->and(fn () => serialize($unknown))->toThrow(LogicException::class);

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
        metrics: null,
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
    expect(array_map(static fn ($f): string => $f->code, $badFindings))
        ->toContain('controllm.doctor.wire_job_timeout_too_short');

    $badQueueCheck = new ControLlmDoctorCheck(
        config: new ConfigRepository([
            'database' => ['connections' => ['sqlite' => ['driver' => 'sqlite']]],
            'queue' => ['default' => 'redis', 'connections' => ['redis' => ['retry_after' => 140]]],
        ]),
        options: new ControLlmOptions(connection: 'sqlite'),
    );
    expect(array_map(static fn ($f): string => $f->code, $badQueueCheck->run(new DoctorContext)))
        ->toContain('controllm.doctor.queue_retry_after_too_short');

    $goodCheck = new ControLlmDoctorCheck(
        config: new ConfigRepository([
            'database' => ['connections' => ['sqlite' => ['driver' => 'sqlite']]],
            'queue' => ['default' => 'redis', 'connections' => ['redis' => ['retry_after' => 300]]],
        ]),
        options: new ControLlmOptions(connection: 'sqlite'),
    );
    expect(array_map(static fn ($f): string => $f->code, $goodCheck->run(new DoctorContext)))
        ->toBe(['controllm.doctor.healthy']);
});

it('disables AgentHub webhook route by default (S-7 opt-in)', function (): void {
    $this->postJson('/api/agenthub/v1/webhook', [])->assertNotFound();
});

it('enforces S-7 HMAC signature and ±300s timestamp skew on opt-in AgentHub webhook route', function (): void {
    $this->enableWebhookRoute = true;
    $this->refreshApplication();

    $this->app->instance(AsyncOperationWake::class, new class implements AsyncOperationWake
    {
        public function wakeForPhysicalCall(string $physicalCallId): bool
        {
            return true;
        }
    });

    $body = json_encode([
        'event_id' => (string) Str::uuid7(),
        'job_id' => (string) Str::uuid7(),
        'status' => 'running',
    ], JSON_THROW_ON_ERROR);

    $staleTimestamp = CarbonImmutable::now()->getTimestamp() - 301;
    $staleSig = hash_hmac('sha256', $staleTimestamp.'.'.$body, 'test-webhook-secret-value');
    $this->call('POST', '/api/agenthub/v1/webhook', [], [], [], [
        'HTTP_X_AGENTHUB_SIGNATURE_256' => "t={$staleTimestamp},v1={$staleSig}",
        'CONTENT_TYPE' => 'application/json',
    ], $body)->assertStatus(401);

    $freshTimestamp = CarbonImmutable::now()->getTimestamp();
    $badSig = str_repeat('0', 64);
    $this->call('POST', '/api/agenthub/v1/webhook', [], [], [], [
        'HTTP_X_AGENTHUB_SIGNATURE_256' => "t={$freshTimestamp},v1={$badSig}",
        'CONTENT_TYPE' => 'application/json',
    ], $body)->assertStatus(401);

    $goodSig = hash_hmac('sha256', $freshTimestamp.'.'.$body, 'test-webhook-secret-value');
    $this->call('POST', '/api/agenthub/v1/webhook', [], [], [], [
        'HTTP_X_AGENTHUB_SIGNATURE_256' => "t={$freshTimestamp},v1={$goodSig}",
        'CONTENT_TYPE' => 'application/json',
    ], $body)->assertStatus(200)->assertJson(['ignored' => true]);
});
