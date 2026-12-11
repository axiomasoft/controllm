<?php

declare(strict_types=1);

namespace ControLlm\Errors;

use ControLlm\Contracts\Transport\PreparedTransport;
use Packman\Attributes\Api;
use RuntimeException;
use Throwable;

/**
 * Thrown by a {@see PreparedTransport} when the dispatch window expired before wire send.
 */
#[Api(since: '1.0')]
final class DispatchWindowExpiredException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly bool $provedNotSent,
        public readonly ?string $transportAttemptId = null,
        public readonly ?string $evidenceCode = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
