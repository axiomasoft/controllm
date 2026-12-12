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
 * Static eligibility guard enforcing the configurable OpenAI direct-API prompt token barrier.
 */
#[Api(since: '1.0')]
final readonly class ProviderPromptLimitRule implements TargetEligibilityRule
{
    public const int DEFAULT_OPENAI_MAX_PROMPT_TOKENS = 240_000;

    #[Override]
    public function key(): string
    {
        return 'provider_prompt_limit';
    }

    #[Override]
    public function evaluate(TargetCandidate $candidate, RoutingContext $context): RuleVerdict
    {
        $hasDirectCap = in_array('execution_via:direct_api', $candidate->capabilities, true);
        $hasAnyExecutionVia = false;
        foreach ($candidate->capabilities as $cap) {
            if (str_starts_with($cap, 'execution_via:')) {
                $hasAnyExecutionVia = true;
                break;
            }
        }
        $isNonDirect = $hasAnyExecutionVia && ! $hasDirectCap;
        if ($candidate->providerKey !== 'openai' || $isNonDirect) {
            return RuleVerdict::allow();
        }

        $rawLimit = $context->attributes['openai_max_prompt_tokens'] ?? self::DEFAULT_OPENAI_MAX_PROMPT_TOKENS;
        $limit = is_int($rawLimit) && $rawLimit > 0 ? $rawLimit : self::DEFAULT_OPENAI_MAX_PROMPT_TOKENS;

        if ($context->promptTokens > $limit) {
            return RuleVerdict::deny('openai_max_prompt_tokens_exceeded');
        }

        return RuleVerdict::allow();
    }
}
