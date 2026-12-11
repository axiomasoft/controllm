<?php

declare(strict_types=1);

namespace ControLlm\Application\Routing\Rules;

use ControLlm\Configuration\RoutingOptions;
use ControLlm\Contracts\Routing\TargetEligibilityRule;
use ControLlm\Domain\Dto\Routing\RoutingContext;
use ControLlm\Domain\Dto\Routing\RuleVerdict;
use ControLlm\Domain\Dto\Routing\TargetCandidate;
use Override;
use Packman\Attributes\Api;

/**
 * Static eligibility guard rejecting `metered_api` targets when paid API fallback is disabled,
 * unless the canonical purpose is explicitly exempted via {@see RoutingOptions::$paidFallbackExemptPurposes}.
 */
#[Api(since: '1.0')]
final readonly class PaidApiFallbackRule implements TargetEligibilityRule
{
    public function __construct(
        private RoutingOptions $routingOptions = new RoutingOptions,
    ) {}

    #[Override]
    public function key(): string
    {
        return 'paid_api_fallback';
    }

    #[Override]
    public function evaluate(TargetCandidate $candidate, RoutingContext $context): RuleVerdict
    {
        if ($candidate->billingMode !== 'metered_api' || $context->allowPaidApiFallback) {
            return RuleVerdict::allow();
        }

        if (in_array($context->canonicalPurpose, $this->routingOptions->paidFallbackExemptPurposes, true)) {
            return RuleVerdict::allow();
        }

        if (array_key_exists('has_non_api_fallback_context', $context->attributes)
            && ! (bool) $context->attributes['has_non_api_fallback_context']) {
            return RuleVerdict::allow();
        }

        return RuleVerdict::deny('paid_api_fallback_disabled');
    }
}
