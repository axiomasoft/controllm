<?php

declare(strict_types=1);

namespace ControLlm\Domain\Dto\Routing;

use ControLlm\Contracts\Routing\TargetEligibilityRule;
use Packman\Attributes\Api;

/**
 * Verdict returned by a {@see TargetEligibilityRule}.
 */
#[Api(since: '1.0')]
final readonly class RuleVerdict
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
