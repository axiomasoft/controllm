<?php

declare(strict_types=1);

namespace ControLlm\Application\Routing\Rules;

use ControLlm\Contracts\Routing\TargetEligibilityRule;
use ControLlm\Domain\Dto\Routing\RoutingContext;
use ControLlm\Domain\Dto\Routing\RuleVerdict;
use ControLlm\Domain\Dto\Routing\TargetCandidate;
use ControLlm\Infrastructure\Eloquent\ExecutionTarget;
use Override;
use Packman\Attributes\Api;

/**
 * Static eligibility guard rejecting inactive, disabled, unavailable, or excluded targets.
 */
#[Api(since: '1.0')]
final readonly class ActiveAvailabilityRule implements TargetEligibilityRule
{
    #[Override]
    public function key(): string
    {
        return 'active_availability';
    }

    #[Override]
    public function evaluate(TargetCandidate $candidate, RoutingContext $context): RuleVerdict
    {
        if (! $candidate->isActive || ! $candidate->locallyEnabled || ! $candidate->isAvailableRemote) {
            return RuleVerdict::deny('disabled');
        }

        if ($candidate->availability !== null && in_array($candidate->availability, ExecutionTarget::UNAVAILABLE_FOR_NEW_RUNS, true)) {
            return RuleVerdict::deny('target_unavailable:'.$candidate->availability);
        }

        if (in_array($candidate->targetId, $context->excludedTargetIds, true)) {
            return RuleVerdict::deny('excluded_target');
        }

        return RuleVerdict::allow();
    }
}
