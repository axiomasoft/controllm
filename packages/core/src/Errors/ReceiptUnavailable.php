<?php

declare(strict_types=1);

namespace ControLlm\Errors;

use Packman\Attributes\Api;
use RuntimeException;

/**
 * Thrown when a verified provider receipt cannot be loaded or verified.
 */
#[Api(since: '1.0')]
final class ReceiptUnavailable extends RuntimeException {}
