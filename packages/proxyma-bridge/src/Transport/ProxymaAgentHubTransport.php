<?php

declare(strict_types=1);

namespace ControLlm\ProxymaBridge\Transport;

use ControLlm\Application\AgentHub\AgentHubConnection;
use ControLlm\Configuration\AgentHubOptions;
use ControLlm\Contracts\AgentHub\AgentHubCatalogTransport;
use ControLlm\Contracts\AgentHub\AgentHubWebhookTransport;
use ControLlm\Contracts\Security\SecretRedactor;
use ControLlm\Contracts\Settings\RoutingSettingsProvider;
use ControLlm\Infrastructure\Time\Monotonic;
use ControLlm\Infrastructure\Transport\ProviderEndpointPolicy;
use DateTimeImmutable;
use DateTimeZone;
use JsonException;
use Override;
use Packman\Attributes\Api;
use Proxyma\Contracts\Execution\OutboundClient;
use Proxyma\Domain\Execution\DecodedTextBody;
use Proxyma\Domain\Execution\Duration;
use Proxyma\Domain\Execution\ExecutionBlocked;
use Proxyma\Domain\Execution\ExecutionContext;
use Proxyma\Domain\Execution\ExecutionDeferred;
use Proxyma\Domain\Execution\ExecutionResult;
use Proxyma\Domain\Execution\ExecutionSucceeded;
use Proxyma\Domain\Execution\IdempotencyClass;
use Proxyma\Domain\Execution\OperationCorrelation;
use Proxyma\Domain\Execution\OutboundRequest;
use Proxyma\Domain\Execution\OwnerRef;
use Proxyma\Domain\Execution\PreparedHeaders;
use Proxyma\Domain\Execution\RawResponseBody;
use Proxyma\Domain\Execution\RequestTimeoutPolicy;
use Proxyma\Domain\Execution\SafeUrl;
use Proxyma\Domain\Execution\Uuid;
use Proxyma\Domain\Execution\WireBody;
use Proxyma\Domain\Policy\SubjectChain;
use Proxyma\Domain\Policy\SubjectRef;
use Proxyma\Domain\Policy\TenantKey;
use RuntimeException;

/**
 * Proxyma OutboundClient transport for AgentHub catalog, webhook, and host service calls.
 */
#[Api(since: '1.0')]
final readonly class ProxymaAgentHubTransport implements AgentHubCatalogTransport, AgentHubWebhookTransport
{
    public function __construct(
        private OutboundClient $outbound,
        private ?Uuid $targetId = null,
        private AgentHubOptions $options = new AgentHubOptions,
        private ?RoutingSettingsProvider $routingSettings = null,
        private ?ProviderEndpointPolicy $endpointPolicy = null,
        private ?SecretRedactor $redactor = null,
        private ?TenantKey $tenant = null,
    ) {}

    public function exchange(OutboundRequest $request, ExecutionContext $context): ExecutionResult
    {
        return $this->outbound->execute($request, $context);
    }

    /** @return array<string, mixed> */
    #[Override]
    public function fetchCatalog(string $connectionId): array
    {
        $connection = AgentHubConnection::fromOptions(
            options: $this->options,
            routingSettings: $this->routingSettings,
            endpointPolicy: $this->endpointPolicy,
            redactor: $this->redactor,
            connectionId: $connectionId,
        );

        $url = $connection->endpoint('/v1/catalog');
        $timeoutMs = 30_000;
        $request = new OutboundRequest(
            operationId: Uuid::random(),
            targetId: $this->targetId ?? Uuid::random(),
            method: 'GET',
            url: new SafeUrl($url),
            timeouts: new RequestTimeoutPolicy(connectTimeoutMs: min(10_000, $timeoutMs), readTimeoutMs: $timeoutMs, totalTimeoutMs: $timeoutMs, maxAttempts: 1),
            idempotency: IdempotencyClass::ReadOnly,
            headers: new PreparedHeaders([
                'Authorization' => 'Bearer '.$connection->token(),
                'Accept' => 'application/json',
            ]),
            trafficKey: 'agenthub.catalog',
            sendLimit: 1,
        );

        $result = $this->execute($request, $timeoutMs, 'agenthub.catalog');
        $body = self::extractTextBody($result, 'AgentHub catalog');

        try {
            $decoded = json_decode($body['body'], true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('AgentHub catalog returned invalid JSON.', 0, $exception);
        }

        if (! is_array($decoded)) {
            throw new RuntimeException('AgentHub catalog response must be a JSON object.');
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /** @return array{status: int, body: string} */
    #[Override]
    public function registerWebhook(string $connectionId, string $webhookUrl, string $secret): array
    {
        $connection = AgentHubConnection::fromOptions(
            options: $this->options,
            routingSettings: $this->routingSettings,
            endpointPolicy: $this->endpointPolicy,
            redactor: $this->redactor,
            connectionId: $connectionId,
        );

        $payload = json_encode(['url' => $webhookUrl, 'secret' => $secret], JSON_THROW_ON_ERROR);
        $timeoutMs = 30_000;
        $request = new OutboundRequest(
            operationId: Uuid::random(),
            targetId: $this->targetId ?? Uuid::random(),
            method: 'POST',
            url: new SafeUrl($connection->endpoint('/v1/webhooks')),
            timeouts: new RequestTimeoutPolicy(connectTimeoutMs: min(10_000, $timeoutMs), readTimeoutMs: $timeoutMs, totalTimeoutMs: $timeoutMs, maxAttempts: 1),
            idempotency: IdempotencyClass::AmbiguousWrite,
            headers: new PreparedHeaders([
                'Authorization' => 'Bearer '.$connection->token(),
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ]),
            body: WireBody::fromString($payload),
            trafficKey: 'agenthub.webhook',
            sendLimit: 1,
        );

        $result = $this->execute($request, $timeoutMs, 'agenthub.webhook');

        return self::extractTextBody($result, 'AgentHub webhook registration');
    }

    private function execute(OutboundRequest $request, int $timeoutMs, string $scope): ExecutionResult
    {
        $tenant = $this->tenant ?? TenantKey::system();
        $deadlineAt = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('+'.max(1, intdiv($timeoutMs, 1000) + 5).' seconds');
        $context = new ExecutionContext(
            operation: new OperationCorrelation(
                operationId: $request->operationId,
                owner: new OwnerRef($tenant, 'controllm', $request->operationId->value, $request->operationId->value),
                deadlineAt: $deadlineAt,
                externalOperationKey: $scope,
            ),
            subjects: new SubjectChain(new SubjectRef($tenant, 'provider', 'agenthub')),
            remainingSlice: new Duration($timeoutMs + 5000),
            monotonicDeadlineNs: Monotonic::nanoseconds() + ($timeoutMs + 5_000) * 1_000_000,
        );

        return $this->outbound->execute($request, $context);
    }

    /** @return array{status: int, body: string} */
    private static function extractTextBody(ExecutionResult $result, string $label): array
    {
        if ($result instanceof ExecutionSucceeded) {
            $body = $result->response->body;
            $text = match (true) {
                $body instanceof DecodedTextBody => $body->text,
                $body instanceof RawResponseBody => $body->bytes(),
                default => '',
            };

            return ['status' => $result->response->statusCode, 'body' => $text];
        }

        if ($result instanceof ExecutionDeferred && $result->lastDeliveredResponse !== null) {
            $body = $result->lastDeliveredResponse->body;
            $text = match (true) {
                $body instanceof DecodedTextBody => $body->text,
                $body instanceof RawResponseBody => $body->bytes(),
                default => '',
            };

            return ['status' => $result->lastDeliveredResponse->statusCode, 'body' => $text];
        }

        $reason = match (true) {
            $result instanceof ExecutionBlocked => $result->reason->value,
            $result instanceof ExecutionDeferred => $result->reason->value,
            default => $result::class,
        };

        throw new RuntimeException("{$label} outbound request failed ({$reason}).");
    }
}
