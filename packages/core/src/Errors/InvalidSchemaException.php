<?php

declare(strict_types=1);

namespace ControLlm\Errors;

use InvalidArgumentException;
use Packman\Attributes\Api;

/**
 * Thrown when a structured-output DTO violates JSON Schema or provider FSM constraints.
 */
#[Api(since: '1.0')]
final class InvalidSchemaException extends InvalidArgumentException {}
