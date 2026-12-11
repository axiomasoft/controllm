<?php

declare(strict_types=1);

namespace ControLlm\Errors;

use Packman\Attributes\Api;
use RuntimeException;
use Throwable;

/**
 * Thrown when an LLM operation is denied by budget, quota, or policy gates.
 */
#[Api(since: '1.0')]
final class OperationDenied extends RuntimeException
{
    public function __construct(
        string $message = '',
        int $code = 0,
        ?Throwable $previous = null,
        public readonly ?int $retryAfterSeconds = null,
    ) {
        parent::__construct($message, $code, $previous);
    }
}
