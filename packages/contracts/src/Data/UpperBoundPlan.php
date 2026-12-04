<?php

declare(strict_types=1);

namespace ControLLM\Contracts\Data;

final readonly class UpperBoundPlan
{
    public function __construct(
        public int $effectiveMaxOutputTokens,
        public int $effectiveMaxReasoningTokens,
        public int $effectiveCombinedCap,
    ) {}
}
