<?php

declare(strict_types=1);

namespace ControLlm\Errors;

use Packman\Attributes\Api;
use RuntimeException;

/**
 * Thrown when an early inbound async webhook cannot be durably buffered because the cache store is unavailable.
 */
#[Api(since: '1.0')]
final class WebhookBufferUnavailableException extends RuntimeException {}
