<?php

declare(strict_types=1);

namespace ControLlm\Errors;

use Packman\Attributes\Api;
use RuntimeException;

/**
 * Thrown when a signed rate card snapshot fails Ed25519 signature, digest, or validity-window verification.
 */
#[Api(since: '1.3')]
final class InvalidRateCardSignatureException extends RuntimeException {}
