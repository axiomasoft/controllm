<?php

declare(strict_types=1);

namespace ControLlm\Infrastructure\Repositories\Catalog;

use ControLlm\Configuration\ControLlmOptions;
use ControLlm\Contracts\Routing\PurposeAliasResolver;
use ControLlm\Domain\Enums\PurposeAliasContext;
use ControLlm\Infrastructure\Eloquent\LlmRoutingPolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Packman\Attributes\Api;

/**
 * Routing policy lookup and upsert repository using `scope_key` and `criteria jsonb` predicates.
 */
#[Api(since: '1.0')]
final readonly class LlmRoutingPolicyRepository
{
    /** @param iterable<PurposeAliasResolver> $aliasResolvers */
    public function __construct(
        private iterable $aliasResolvers = [],
        private ControLlmOptions $options = new ControLlmOptions,
    ) {}

    /**
     * @param  iterable<PurposeAliasResolver>  $aliasResolvers
     * @return list<string>
     */
    public static function purposeCandidatesFor(string $purpose, iterable $aliasResolvers = []): array
    {
        $purposeCandidates = [$purpose];
        foreach ($aliasResolvers as $resolver) {
            $canonical = $resolver->canonicalPurpose($purpose, PurposeAliasContext::PolicyLookup);
            if ($canonical !== null && $canonical !== '') {
                $purposeCandidates[] = $canonical;
            }
        }

        return array_values(array_unique($purposeCandidates));
    }

    /**
     * Shared production matching predicates (`scope_key`, `purpose`, `complexity_tier`, JSONB `criteria` page range).
     *
     * @param  Builder<LlmRoutingPolicy>  $query
     * @param  iterable<PurposeAliasResolver>  $aliasResolvers
     */
    public static function applyRequestPredicates(
        Builder $query,
        string $scopeKey,
        string $purpose,
        string $tier,
        int $pageCount,
        iterable $aliasResolvers = [],
    ): void {
        $baseQuery = $query->getQuery();
        $baseQuery
            ->whereIn('purpose', self::purposeCandidatesFor($purpose, $aliasResolvers))
            ->whereIn('scope_key', array_values(array_unique([$scopeKey, 'any'])))
            ->whereIn('complexity_tier', array_values(array_unique([$tier, 'any'])));
        $query
            ->where(static function (Builder $sub) use ($pageCount): void {
                $subBase = $sub->getQuery();
                $subBase->whereRaw("(criteria->>'min_pages')::int IS NULL")
                    ->orWhereRaw("(criteria->>'min_pages')::int <= ?", [$pageCount]);
            })
            ->where(static function (Builder $sub) use ($pageCount): void {
                $subBase = $sub->getQuery();
                $subBase->whereRaw("(criteria->>'max_pages')::int IS NULL")
                    ->orWhereRaw("(criteria->>'max_pages')::int >= ?", [$pageCount]);
            });
    }

    /**
     * Evaluates the shared production matching predicates against an individual policy instance.
     *
     * @param  iterable<PurposeAliasResolver>  $aliasResolvers
     */
    public static function policyMismatchReason(
        LlmRoutingPolicy $policy,
        string $scopeKey,
        string $purpose,
        string $tier,
        int $pageCount,
        iterable $aliasResolvers = [],
    ): ?string {
        if (! in_array($policy->scope_key, array_values(array_unique([$scopeKey, 'any'])), true)) {
            return 'policy_scope_key_mismatch';
        }

        if (! in_array($policy->purpose, self::purposeCandidatesFor($purpose, $aliasResolvers), true)) {
            return 'policy_purpose_mismatch';
        }

        if (! in_array($policy->complexity_tier, array_values(array_unique([$tier, 'any'])), true)) {
            return 'policy_complexity_tier_mismatch';
        }

        $minPages = $policy->minPages();
        $maxPages = $policy->maxPages();
        if (($minPages !== null && $minPages > $pageCount)
            || ($maxPages !== null && $maxPages < $pageCount)) {
            return 'policy_page_range_mismatch';
        }

        return null;
    }

    /**
     * Returns active routing policies ordered by exact `scope_key` -> 'any', exact `complexity_tier` -> 'any',
     * page-range specificity, `priority` ASC, exact `purpose`, and `id` ASC tie-breaker.
     *
     * @return Collection<int, LlmRoutingPolicy>
     */
    public function candidatesFor(string $scopeKey, string $purpose, string $tier, int $pageCount = 1): Collection
    {
        $query = LlmRoutingPolicy::on($this->options->connection)
            ->with(['model', 'pinnedAccount'])
            ->where('is_active', true);

        self::applyRequestPredicates($query, $scopeKey, $purpose, $tier, $pageCount, $this->aliasResolvers);

        $filtered = $query->whereHas('model', static function (Builder $modelQuery): void {
            $modelQuery->where('is_active', true);
        });

        $filtered->getQuery()
            ->orderByRaw('CASE WHEN scope_key = ? THEN 0 ELSE 1 END', [$scopeKey])
            ->orderByRaw('CASE WHEN complexity_tier = ? THEN 0 ELSE 1 END', [$tier])
            ->orderByRaw("CASE WHEN (criteria->>'min_pages')::int IS NOT NULL AND (criteria->>'max_pages')::int IS NOT NULL THEN 0 WHEN (criteria->>'min_pages')::int IS NOT NULL OR (criteria->>'max_pages')::int IS NOT NULL THEN 1 ELSE 2 END")
            ->orderByRaw("(COALESCE((criteria->>'max_pages')::int, 2147483647) - COALESCE((criteria->>'min_pages')::int, 1)) ASC")
            ->orderBy('priority')
            ->orderByRaw('CASE WHEN purpose = ? THEN 0 ELSE 1 END', [$purpose])
            ->orderBy('id');

        return $filtered->get();
    }

    /**
     * Upserts a routing policy by `(scope_key, purpose, complexity_tier, priority)`.
     * The `revision` column is maintained by the PostgreSQL trigger `{$p}routing_policy_revision`.
     *
     * @param  array{
     *     scope_key: string,
     *     purpose: string,
     *     complexity_tier: string,
     *     priority: int,
     *     model_id: int,
     *     preferred_execution_via?: ?string,
     *     pinned_account_id?: ?string,
     *     input_mode?: string,
     *     service_tier?: string,
     *     effort?: ?string,
     *     max_output_tokens?: ?int,
     *     max_cost_usd_micros?: ?int,
     *     criteria?: array<string, mixed>,
     *     criteria_schema_version?: int,
     *     is_active?: bool
     * }  $attributes
     */
    public function upsert(array $attributes): LlmRoutingPolicy
    {
        $policy = LlmRoutingPolicy::on($this->options->connection)->firstOrNew([
            'scope_key' => $attributes['scope_key'],
            'purpose' => $attributes['purpose'],
            'complexity_tier' => $attributes['complexity_tier'],
            'priority' => $attributes['priority'],
        ]);

        $policy->fill([
            'model_id' => $attributes['model_id'],
            'preferred_execution_via' => $attributes['preferred_execution_via'] ?? null,
            'pinned_account_id' => $attributes['pinned_account_id'] ?? null,
            'input_mode' => $attributes['input_mode'] ?? 'auto',
            'service_tier' => $attributes['service_tier'] ?? 'standard',
            'effort' => $attributes['effort'] ?? null,
            'max_output_tokens' => $attributes['max_output_tokens'] ?? null,
            'max_cost_usd_micros' => $attributes['max_cost_usd_micros'] ?? null,
            'criteria' => $attributes['criteria'] ?? [],
            'criteria_schema_version' => $attributes['criteria_schema_version'] ?? 1,
            'is_active' => $attributes['is_active'] ?? true,
        ]);
        $policy->save();

        return $policy;
    }
}
