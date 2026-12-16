<?php

declare(strict_types=1);

namespace ControLlm\Errors;

use Packman\Attributes\Api;
use RuntimeException;

/**
 * Thrown when a paid modality lacks a provable pre-flight upper bound or model clamping capability.
 */
#[Api(since: '1.3')]
final class UnprovableUpperBoundException extends RuntimeException {}
