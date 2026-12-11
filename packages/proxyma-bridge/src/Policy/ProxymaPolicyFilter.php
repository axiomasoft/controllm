<?php

declare(strict_types=1);

namespace ControLlm\ProxymaBridge\Policy;

use Packman\Attributes\Api;
use Proxyma\Domain\Policy\BudgetConstraint;
use Proxyma\Domain\Policy\EffectivePolicy;

/**
 * Filters Proxyma EffectivePolicy constraints so probe budgets never throttle LLM provider traffic.
 */
#[Api(since: '1.0')]
final readonly class ProxymaPolicyFilter
{
    public static function withoutProbeBudgets(EffectivePolicy $policy): EffectivePolicy
    {
        $filtered = array_values(array_filter(
            $policy->budgets,
            static fn (BudgetConstraint $budget): bool => ! str_starts_with($budget->scopeKey, 'probe:'),
        ));

        if (count($filtered) === count($policy->budgets)) {
            return $policy;
        }

        return new EffectivePolicy(
            tenantKey: $policy->tenantKey,
            subjectChain: $policy->subjectChain,
            targetId: $policy->targetId,
            destinationPolicyKey: $policy->destinationPolicyKey,
            trafficKey: $policy->trafficKey,
            routeProfileId: $policy->routeProfileId,
            routeProfileKey: $policy->routeProfileKey,
            routeProfileRevision: $policy->routeProfileRevision,
            allowedProfileKeys: $policy->allowedProfileKeys,
            timeouts: $policy->timeouts,
            retryDelaysDisabled: $policy->retryDelaysDisabled,
            allowDirectRoute: $policy->allowDirectRoute,
            strategyKey: $policy->strategyKey,
            outcomePolicyKey: $policy->outcomePolicyKey,
            deniedRoutes: $policy->deniedRoutes,
            allowedDestinations: $policy->allowedDestinations,
            budgets: $filtered,
            values: $policy->values,
            disabledSettings: $policy->disabledSettings,
            layerRevisions: $policy->layerRevisions,
            appliedLayers: $policy->appliedLayers,
            explanations: $policy->explanations,
            effectiveRevision: $policy->effectiveRevision,
            policyHash: $policy->policyHash,
            schemaVersion: $policy->schemaVersion,
            authorityVersions: $policy->authorityVersions,
        );
    }
}
