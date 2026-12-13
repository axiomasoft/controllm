<?php

declare(strict_types=1);

namespace ControLlm\Infrastructure\Transport;

use ControLlm\Application\Execution\ProviderTransportOutcome;
use ControLlm\Application\Execution\ProviderWireRequest;
use ControLlm\Contracts\Transport\PreparedTransport;
use ControLlm\Errors\DispatchWindowExpiredException;
use ControLlm\Errors\OperationDenied;
use ControLlm\Infrastructure\Database\TransactionGuard;
use ControLlm\Infrastructure\Time\Monotonic;
use Illuminate\Support\Facades\DB;
use LogicException;
use Override;
use Packman\Attributes\Api;
use SensitiveParameter;

/**
 * Single-use direct prepared transport enforcing pre-socket monotonic dispatch deadline and non-transactional send.
 */
#[Api(since: '1.0')]
final class DirectPreparedTransport implements PreparedTransport
{
    private bool $consumed = false;

    public function __construct(
        private readonly DirectHttpTransport $http,
        private readonly string $expectedFingerprint,
        private readonly string $physicalCallId,
        #[SensitiveParameter]
        private readonly string $apiKey,
        private readonly int $latestStartNs,
        private readonly ?string $connection = null,
    ) {}

    #[Override]
    public function sendOnce(ProviderWireRequest $wire): ProviderTransportOutcome
    {
        if ($this->consumed) {
            throw new LogicException('PreparedTransport is single-use and has already been consumed.');
        }

        $this->consumed = true;

        TransactionGuard::forbidActive(
            operation: 'DirectPreparedTransport::sendOnce',
            connection: DB::connection($this->connection),
            message: 'Provider HTTP I/O is forbidden inside an open database transaction.',
        );

        if ($wire->fingerprint !== $this->expectedFingerprint) {
            throw new OperationDenied('wire_fingerprint_mismatch');
        }

        if (Monotonic::nanoseconds() >= $this->latestStartNs) {
            throw new DispatchWindowExpiredException(
                message: 'Prepared transport dispatch window expired before opening socket.',
                provedNotSent: true,
                transportAttemptId: $this->physicalCallId,
                evidenceCode: 'dispatch_window_expired_pre_socket',
            );
        }

        return $this->http->send($wire, $this->apiKey, $this->physicalCallId);
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return [
            'physical_call_id' => $this->physicalCallId,
            'expected_fingerprint' => $this->expectedFingerprint,
            'consumed' => $this->consumed ? 'true' : 'false',
            'api_key' => '[REDACTED]',
        ];
    }

    /** @return array<string, mixed> */
    public function __serialize(): array
    {
        throw new LogicException('DirectPreparedTransport contains single-use send capability and cannot be serialized.');
    }

    public function __clone(): void
    {
        throw new LogicException('DirectPreparedTransport cannot be cloned.');
    }
}
