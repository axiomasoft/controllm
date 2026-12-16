<?php

declare(strict_types=1);

namespace ControLlm\Errors;

use Packman\Attributes\Api;
use RuntimeException;

/**
 * Thrown when a metering settlement encounters a conflicting state or idempotency violation.
 */
#[Api(since: '1.3')]
final class SettlementConflictException extends RuntimeException {}
