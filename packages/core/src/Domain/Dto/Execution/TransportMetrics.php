<?php

declare(strict_types=1);

namespace ControLlm\Domain\Dto\Execution;

use Packman\Attributes\Api;

/**
 * Transport-agnostic timing metrics for fail-closed pre-send verification.
 */
#[Api(since: '1.0')]
final readonly class TransportMetrics
{
    public function __construct(
        public ?float $tlsHandshakeMs = null,
        public ?float $firstByteMs = null,
        public ?float $totalMs = null,
    ) {}
}
