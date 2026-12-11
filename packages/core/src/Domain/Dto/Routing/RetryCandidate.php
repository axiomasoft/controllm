<?php

declare(strict_types=1);

namespace ControLlm\Domain\Dto\Routing;

use ControLlm\Contracts\Execution\RetryEligibilityPolicy;
use ControLlm\Domain\Enums\ReceiptOutcome;
use Packman\Attributes\Api;

/**
 * Immutable candidate snapshot for {@see RetryEligibilityPolicy}.
 */
#[Api(since: '1.0')]
final readonly class RetryCandidate
{
    public function __construct(
        public string $physicalCallId,
        public string $billingMode,
        public string $billingTier,
        public ReceiptOutcome $outcome,
        public ?string $costActual = null,
        public ?string $failureCode = null,
    ) {}
}
