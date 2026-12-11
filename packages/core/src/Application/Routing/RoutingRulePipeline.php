<?php

declare(strict_types=1);

namespace ControLlm\Application\Routing;

use ControLlm\Application\Routing\Rules\ActiveAvailabilityRule;
use ControLlm\Application\Routing\Rules\BillingTierGuardRule;
use ControLlm\Application\Routing\Rules\ContextWindowRule;
use ControLlm\Application\Routing\Rules\PaidApiFallbackRule;
use ControLlm\Application\Routing\Rules\ProviderPromptLimitRule;
use ControLlm\Configuration\RoutingOptions;
use ControLlm\Contracts\Routing\PurposeAliasResolver;
use ControLlm\Contracts\Routing\TargetEligibilityRule;
use ControLlm\Contracts\Routing\TargetScoringRule;
use ControLlm\Domain\Dto\Routing\RoutingContext;
use ControLlm\Domain\Dto\Routing\RuleVerdict;
use ControLlm\Domain\Dto\Routing\TargetCandidate;
use ControLlm\Domain\Enums\PurposeAliasContext;
use ControLlm\Errors\RoutingAliasConflict;
use Packman\Attributes\Internal;

/**
 * Pure Static-phase rule pipeline executing built-in guards, host eligibility/scoring slots,
 * and deterministic purpose-alias resolution without database locks or I/O.
 *
 * @internal
 */
#[Internal]
final readonly class RoutingRulePipeline
{
    /** @var list<TargetEligibilityRule> */
    private array $builtInEligibilityRules;

    /** @var list<TargetEligibilityRule> */
    private array $hostEligibilityRules;

    /** @var list<TargetScoringRule> */
    private array $scoringRules;

    /** @var list<PurposeAliasResolver> */
    private array $aliasResolvers;

    /**
     * @param  iterable<TargetEligibilityRule>  $hostEligibilityRules
     * @param  iterable<TargetScoringRule>  $scoringRules
     * @param  iterable<PurposeAliasResolver>  $aliasResolvers
     */
    public function __construct(
        private RoutingOptions $routingOptions = new RoutingOptions,
        iterable $hostEligibilityRules = [],
        iterable $scoringRules = [],
        iterable $aliasResolvers = [],
    ) {
        $this->builtInEligibilityRules = [
            new ActiveAvailabilityRule,
            new BillingTierGuardRule,
            new PaidApiFallbackRule($this->routingOptions),
            new ContextWindowRule,
            new ProviderPromptLimitRule,
        ];

        $hostEligibility = [];
        foreach ($hostEligibilityRules as $rule) {
            $hostEligibility[] = $rule;
        }
        $this->hostEligibilityRules = $hostEligibility;

        $scoring = [];
        foreach ($scoringRules as $rule) {
            $scoring[] = $rule;
        }
        $this->scoringRules = $scoring;

        $aliases = [];
        foreach ($aliasResolvers as $resolver) {
            $aliases[] = $resolver;
        }
        $this->aliasResolvers = $aliases;
    }

    public function canonicalPurpose(string $purpose, PurposeAliasContext $context): string
    {
        $resolved = null;

        foreach ($this->aliasResolvers as $resolver) {
            $candidate = $resolver->canonicalPurpose($purpose, $context);
            if ($candidate === null || $candidate === '') {
                continue;
            }

            if ($resolved === null) {
                $resolved = $candidate;

                continue;
            }

            if ($candidate !== $resolved && $this->routingOptions->aliasConflict === 'throw') {
                throw new RoutingAliasConflict($purpose, $resolved, $candidate);
            }
        }

        return $resolved ?? $purpose;
    }

    /**
     * Evaluates built-in Static guards first, then host eligibility slot rules in deterministic order.
     */
    public function evaluateEligibility(TargetCandidate $candidate, RoutingContext $context): RuleVerdict
    {
        foreach ($this->builtInEligibilityRules as $rule) {
            $verdict = $rule->evaluate($candidate, $context);
            if (! $verdict->allowed) {
                return $verdict;
            }
        }

        foreach ($this->hostEligibilityRules as $rule) {
            $verdict = $rule->evaluate($candidate, $context);
            if (! $verdict->allowed) {
                return $verdict;
            }
        }

        return RuleVerdict::allow();
    }

    /**
     * Sums integer contributions from all active {@see TargetScoringRule} plugins.
     */
    public function score(TargetCandidate $candidate, RoutingContext $context): int
    {
        $total = 0;
        foreach ($this->scoringRules as $rule) {
            $total += $rule->score($candidate, $context);
        }

        return $total;
    }

    /**
     * @return list<PurposeAliasResolver>
     */
    public function aliasResolvers(): array
    {
        return $this->aliasResolvers;
    }
}
