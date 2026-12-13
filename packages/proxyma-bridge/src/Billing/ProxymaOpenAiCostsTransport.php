<?php

declare(strict_types=1);

namespace ControLlm\ProxymaBridge\Billing;

use ControLlm\Contracts\Billing\OpenAiCostsTransport;
use ControLlm\Infrastructure\Database\TransactionGuard;
use ControLlm\Infrastructure\Time\Monotonic;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Override;
use Packman\Attributes\Api;
use Proxyma\Contracts\Execution\OutboundClient;
use Proxyma\Domain\Execution\DecodedTextBody;
use Proxyma\Domain\Execution\Duration;
use Proxyma\Domain\Execution\ExecutionBlocked;
use Proxyma\Domain\Execution\ExecutionContext;
use Proxyma\Domain\Execution\ExecutionDeferred;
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
use Proxyma\Domain\Policy\SubjectChain;
use Proxyma\Domain\Policy\SubjectRef;
use Proxyma\Domain\Policy\TenantKey;
use RuntimeException;
use SensitiveParameter;

/**
 * Routes OpenAI Organization Admin Costs GET requests through Proxyma's OutboundClient SPI.
 */
#[Api(since: '1.0')]
final readonly class ProxymaOpenAiCostsTransport implements OpenAiCostsTransport
{
    public function __construct(
        private OutboundClient $outbound,
        private ?Uuid $targetId = null,
        private ?TenantKey $tenant = null,
    ) {}

    /**
     * @return array{status: int, body: string}
     */
    #[Override]
    public function get(string $origin, string $url, #[SensitiveParameter] string $adminKey, int $timeoutSeconds): array
    {
        TransactionGuard::forbidActive('OpenAI Costs HTTP');
        if ($timeoutSeconds < 1) {
            throw new InvalidArgumentException('OpenAI Costs API timeout must be positive.');
        }

        $safeOrigin = new SafeUrl($origin);
        $safeUrl = new SafeUrl($url);
        if (! $safeOrigin->origin->equals($safeUrl->origin)) {
            throw new InvalidArgumentException('OpenAI Costs URL does not match pinned origin.');
        }

        $timeoutMs = $timeoutSeconds * 1000;
        $operationId = Uuid::random();
        $tenant = $this->tenant ?? TenantKey::system();

        $request = new OutboundRequest(
            operationId: $operationId,
            targetId: $this->targetId ?? Uuid::random(),
            method: 'GET',
            url: $safeUrl,
            timeouts: new RequestTimeoutPolicy(
                connectTimeoutMs: min(10_000, $timeoutMs),
                readTimeoutMs: $timeoutMs,
                totalTimeoutMs: $timeoutMs,
                maxAttempts: 1,
            ),
            idempotency: IdempotencyClass::ReadOnly,
            headers: new PreparedHeaders([
                'Authorization' => 'Bearer '.$adminKey,
                'Accept' => 'application/json',
            ]),
            trafficKey: 'llm.openai.costs',
            sendLimit: 1,
        );

        $deadlineAt = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('+'.($timeoutSeconds + 5).' seconds');
        $context = new ExecutionContext(
            operation: new OperationCorrelation(
                operationId: $operationId,
                owner: new OwnerRef($tenant, 'controllm', $operationId->value, $operationId->value),
                deadlineAt: $deadlineAt,
                externalOperationKey: 'llm.openai.costs',
            ),
            subjects: new SubjectChain(new SubjectRef($tenant, 'provider', 'openai')),
            remainingSlice: new Duration($timeoutMs + 5000),
            monotonicDeadlineNs: Monotonic::nanoseconds() + ($timeoutMs + 5_000) * 1_000_000,
        );

        $result = $this->outbound->execute($request, $context);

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

        throw new RuntimeException("OpenAI Costs API outbound request failed ({$reason}).");
    }
}
