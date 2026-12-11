<?php

declare(strict_types=1);

namespace ControLlm\Application\Routing\Policies;

use ControLlm\Contracts\Execution\RetryEligibilityPolicy;
use ControLlm\Domain\Dto\Routing\RetryCandidate;
use ControLlm\Domain\Dto\Routing\RetryDecision;
use Override;
use Packman\Attributes\Internal;

/**
 * Composes {@see DefaultRetryEligibilityPolicy} with host slot policies (strict AND tightening).
 *
 * @internal
 */
#[Internal]
final readonly class CompositeRetryEligibilityPolicy implements RetryEligibilityPolicy
{
    /** @var list<RetryEligibilityPolicy> */
    private array $hostPolicies;

    /**
     * @param  iterable<RetryEligibilityPolicy>  $hostPolicies
     */
    public function __construct(
        private DefaultRetryEligibilityPolicy $defaultPolicy = new DefaultRetryEligibilityPolicy,
        iterable $hostPolicies = [],
    ) {
        $policies = [];
        foreach ($hostPolicies as $policy) {
            $policies[] = $policy;
        }
        $this->hostPolicies = $policies;
    }

    #[Override]
    public function decide(RetryCandidate $candidate): RetryDecision
    {
        $base = $this->defaultPolicy->decide($candidate);
        if (! $base->allowed) {
            return $base;
        }

        foreach ($this->hostPolicies as $policy) {
            $decision = $policy->decide($candidate);
            if (! $decision->allowed) {
                return $decision;
            }
        }

        return RetryDecision::allow();
    }
}
