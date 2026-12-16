<?php

declare(strict_types=1);

namespace ControLlm\Errors;

use Packman\Attributes\Api;
use RuntimeException;

/**
 * Thrown when a provider receipt fails integrity or cryptographic verification.
 */
#[Api(since: '1.3')]
final class ReceiptIntegrityException extends RuntimeException {}
