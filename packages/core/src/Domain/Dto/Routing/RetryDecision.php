<?php

declare(strict_types=1);

namespace ControLlm\Domain\Dto\Routing;

use ControLlm\Contracts\Execution\RetryEligibilityPolicy;
use Packman\Attributes\Api;

/**
 * Decision returned by a {@see RetryEligibilityPolicy}.
 */
#[Api(since: '1.0')]
final readonly class RetryDecision
{
    private function __construct(
        public bool $allowed,
        public ?string $reasonCode = null,
    ) {}

    public static function allow(): self
    {
        return new self(allowed: true);
    }

    public static function deny(string $reasonCode): self
    {
        return new self(allowed: false, reasonCode: $reasonCode);
    }
}
