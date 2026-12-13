<?php

declare(strict_types=1);

namespace ControLlm\ProxymaBridge\Transport;

use Closure;
use ControLlm\Application\Execution\ProviderTransportOutcome;
use ControLlm\Application\Execution\ProviderWireRequest;
use ControLlm\Contracts\Transport\PreparedTransport;
use ControLlm\Domain\Dto\Execution\TransportMetrics;
use ControLlm\Domain\Enums\ProviderTransportFailure;
use ControLlm\Errors\DispatchWindowExpiredException;
use ControLlm\Infrastructure\Time\Monotonic;
use ControLlm\ProxymaBridge\Proof\ProxymaDispatchProofVerifier;
use Illuminate\Support\Facades\DB;
use LogicException;
use Override;
use Packman\Attributes\Api;
use Proxyma\Contracts\Execution\PhysicalTransport;
use Proxyma\Domain\Execution\AttemptResult;
use Proxyma\Domain\Execution\AuthorizedWireRequest;
use Proxyma\Domain\Execution\RawResponseBody;
use Proxyma\Domain\Execution\TransportFailure;
use Proxyma\Domain\Policy\TenantKey;

/**
 * Single-use Proxyma-backed prepared transport with sealed wire verification and fail-closed dispatch proof checks.
 */
#[Api(since: '1.0')]
final class ProxymaPreparedTransport implements PreparedTransport
{
    private bool $consumed = false;

    private readonly AuthorizedWireRequest $request;

    /**
     * @param  Closure(): bool  $canStart
     */
    public function __construct(
        AuthorizedWireRequest $request,
        private readonly ProviderWireRequest $expected,
        private readonly string $physicalCallId,
        private readonly int $latestStartNs,
        private readonly PhysicalTransport $sink,
        private readonly Closure $canStart,
        private readonly ?ProxymaDispatchProofVerifier $proofVerifier = null,
        private readonly ?TenantKey $tenant = null,
        private readonly ?string $connection = null,
    ) {
        if ($request->wire->physicalAttemptId->value !== $physicalCallId
            || $request->wire->method !== $expected->method
            || $request->wire->url->reveal() !== $expected->endpoint
            || ($request->wire->body?->hash->hex ?? hash('sha256', '')) !== $expected->bodyHash
            || ($request->wire->headers->reveal()['content-type'] ?? null) !== $expected->contentType) {
            throw new LogicException('Provider wire does not match the Proxyma capability.');
        }

        $this->request = $request;
    }

    #[Override]
    public function sendOnce(ProviderWireRequest $wire): ProviderTransportOutcome
    {
        if ($this->consumed
            || $wire->fingerprint !== $this->expected->fingerprint
            || DB::connection($this->connection)->transactionLevel() !== 0) {
            throw new LogicException('Transport capability consumed, mismatched, or inside a transaction.');
        }

        $this->consumed = true;

        return $this->sendPackage();
    }

    private function sendPackage(): ProviderTransportOutcome
    {
        if (Monotonic::nanoseconds() > $this->latestStartNs || ! ($this->canStart)()) {
            try {
                $this->request->consume();
            } catch (LogicException $exception) {
                $proved = $this->verifyRefusedNotSent();

                throw new DispatchWindowExpiredException(
                    message: $exception->getMessage(),
                    provedNotSent: $proved,
                    transportAttemptId: $this->physicalCallId,
                    evidenceCode: $proved ? 'dispatch_refused_not_sent' : 'dispatch_window_expired_unproven',
                    previous: $exception,
                );
            }

            // Self-consuming the single-use capability prior to invoking PhysicalTransport::sendOnce()
            // proves that this attempt never entered the physical transport sink.
            throw new DispatchWindowExpiredException(
                message: 'Authorized dispatch window expired before physical send.',
                provedNotSent: true,
                transportAttemptId: $this->physicalCallId,
                evidenceCode: $this->verifyRefusedNotSent() ? 'dispatch_refused_not_sent' : 'dispatch_window_expired_pre_socket',
            );
        }

        try {
            $result = $this->sink->sendOnce($this->request);
        } catch (LogicException $exception) {
            if ($this->verifyRefusedNotSent()) {
                throw new DispatchWindowExpiredException(
                    message: $exception->getMessage(),
                    provedNotSent: true,
                    transportAttemptId: $this->physicalCallId,
                    evidenceCode: 'dispatch_refused_not_sent',
                    previous: $exception,
                );
            }

            throw $exception;
        }

        return self::mapOutcome($this->physicalCallId, $result);
    }

    private function verifyRefusedNotSent(): bool
    {
        if ($this->proofVerifier === null) {
            return false;
        }

        return $this->proofVerifier->isDispatchRefusedNotSent(
            $this->tenant ?? TenantKey::system(),
            $this->request->wire->operationId,
            $this->request->wire->physicalAttemptId,
        );
    }

    private static function mapOutcome(string $physicalCallId, AttemptResult $result): ProviderTransportOutcome
    {
        $response = $result->response;
        $body = $response?->body;
        if ($body !== null && ! $body instanceof RawResponseBody) {
            throw new LogicException('Provider transport requires a bounded raw response.');
        }

        $failure = match ($result->failure) {
            null => null,
            TransportFailure::Connect => ProviderTransportFailure::Connection,
            TransportFailure::ProxyConnect, TransportFailure::ProxyAuth => ProviderTransportFailure::ProxyConnect,
            TransportFailure::Tls => ProviderTransportFailure::Tls,
            TransportFailure::Timeout => ProviderTransportFailure::Timeout,
            TransportFailure::Truncated, TransportFailure::ByteLimit => ProviderTransportFailure::Truncated,
            TransportFailure::Cancelled => ProviderTransportFailure::Deadline,
            default => ProviderTransportFailure::Interrupted,
        };

        $proxyMetrics = $result->metrics;
        $metrics = $proxyMetrics === null ? null : new TransportMetrics(
            tlsHandshakeMs: (float) $proxyMetrics->tlsHandshakeMs,
            firstByteMs: (float) $proxyMetrics->firstByteMs,
            totalMs: (float) $proxyMetrics->totalMs,
        );
        $stats = $proxyMetrics === null ? null : [
            'namelookup_time' => $proxyMetrics->dnsLookupMs / 1000,
            'connect_time' => $proxyMetrics->connectMs / 1000,
            'appconnect_time' => $proxyMetrics->tlsHandshakeMs / 1000,
            'starttransfer_time' => $proxyMetrics->firstByteMs / 1000,
            'total_time' => $proxyMetrics->totalMs / 1000,
            'http_code' => $response === null ? 0 : $response->statusCode,
            'size_download' => $result->wireBytes,
        ];

        return new ProviderTransportOutcome(
            physicalCallId: $physicalCallId,
            status: $response?->statusCode,
            body: $body?->bytes(),
            failure: $failure,
            headers: $response?->head->headers ?? [],
            wireBytes: $result->wireBytes,
            entityBytes: $result->decodedBytes,
            wireMeasured: true,
            curlCode: $result->curlErrorCode,
            stats: $stats,
            metrics: $metrics,
            responseHeadReceived: $result->head !== null,
            cancelledBeforeDispatch: $result->failure === TransportFailure::Cancelled && $proxyMetrics === null,
            proxyAuthFailed: $result->failure === TransportFailure::ProxyAuth,
            transportAttachment: $result,
        );
    }

    /** @return array<string, mixed> */
    public function __serialize(): array
    {
        throw new LogicException('Runtime transport capability cannot be serialized.');
    }

    public function __clone(): void
    {
        throw new LogicException('Runtime transport capability cannot be cloned.');
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['physical_call_id' => $this->physicalCallId];
    }
}
