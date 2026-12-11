<?php

declare(strict_types=1);

namespace ControLlm\Application\Routing\Rules;

use ControLlm\Contracts\Routing\TargetEligibilityRule;
use ControLlm\Domain\Dto\Routing\RoutingContext;
use ControLlm\Domain\Dto\Routing\RuleVerdict;
use ControLlm\Domain\Dto\Routing\TargetCandidate;
use Override;
use Packman\Attributes\Api;

/**
 * Static eligibility guard enforcing the 90% effective context window ceiling.
 */
#[Api(since: '1.0')]
final readonly class ContextWindowRule implements TargetEligibilityRule
{
    #[Override]
    public function key(): string
    {
        return 'context_window';
    }

    #[Override]
    public function evaluate(TargetCandidate $candidate, RoutingContext $context): RuleVerdict
    {
        $rawOutputTokens = $context->attributes['estimated_output_tokens'] ?? 0;
        $outputTokens = is_int($rawOutputTokens) ? max(0, $rawOutputTokens) : 0;
        $totalTokens = max(0, $context->promptTokens) + $outputTokens;

        if ($candidate->effectiveContextTokens <= 0 || $totalTokens * 10 > $candidate->effectiveContextTokens * 9) {
            return RuleVerdict::deny('context_window_exceeded');
        }

        return RuleVerdict::allow();
    }
}
