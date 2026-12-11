<?php

declare(strict_types=1);

namespace ControLlm\Application\Routing\Rules;

use ControLlm\Contracts\Routing\TargetEligibilityRule;
use ControLlm\Domain\Dto\Routing\RoutingContext;
use ControLlm\Domain\Dto\Routing\RuleVerdict;
use ControLlm\Domain\Dto\Routing\TargetCandidate;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use Override;
use Packman\Attributes\Api;

/**
 * Static eligibility guard enforcing the commercial prohibition on free/unverified billing tiers.
 */
#[Api(since: '1.0')]
final readonly class BillingTierGuardRule implements TargetEligibilityRule
{
    #[Override]
    public function key(): string
    {
        return 'billing_tier_guard';
    }

    #[Override]
    public function evaluate(TargetCandidate $candidate, RoutingContext $context): RuleVerdict
    {
        if ($candidate->billingTier === LlmAccount::BANNED_BILLING_TIER
            || $candidate->billingTier === 'unknown_unverified'
            || in_array('allows_free_tier_commercial', $candidate->capabilities, true)) {
            return RuleVerdict::deny('banned_billing_tier');
        }

        return RuleVerdict::allow();
    }
}
