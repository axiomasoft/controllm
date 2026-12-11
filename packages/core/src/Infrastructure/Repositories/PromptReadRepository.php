<?php

declare(strict_types=1);

namespace ControLlm\Infrastructure\Repositories;

use ControLlm\Configuration\ControLlmOptions;
use ControLlm\Contracts\Prompts\DocumentScope;
use ControLlm\Contracts\Prompts\PromptStep;
use ControLlm\Domain\Enums\DocumentTypeScope;
use ControLlm\Infrastructure\Eloquent\Prompt;
use Illuminate\Support\Collection;
use Packman\Attributes\Api;

/**
 * Reads active prompts for system-instruction composition (`PromptComposer`).
 */
#[Api(since: '1.0')]
final readonly class PromptReadRepository
{
    public function __construct(
        private ControLlmOptions $options = new ControLlmOptions,
    ) {}

    /**
     * @param  list<PromptStep>  $steps
     * @return Collection<int, Prompt>
     */
    public function activeForSteps(array $steps, DocumentScope $scope): Collection
    {
        $stepValues = array_map(static fn (PromptStep $step): string => $step->value, $steps);

        $query = Prompt::on($this->options->connection)->where('is_active', true);
        $query->getQuery()
            ->whereIn('step', $stepValues)
            ->whereIn('scope_key', [$scope->key(), DocumentTypeScope::Any->value])
            ->orderBy('step')
            ->orderBy('priority')
            ->orderBy('key');
        $rows = $query->get();

        return $this->resolveFromCollection($rows, $steps, $scope);
    }

    /**
     * Picks one winner per `key` (exact `scope_key` -> `version` DESC -> `id` DESC)
     * and orders by step index in `$steps`, then `priority` ASC and `key` ASC.
     *
     * @param  Collection<int, Prompt>  $prompts
     * @param  list<PromptStep>  $steps
     * @return Collection<int, Prompt>
     */
    public function resolveFromCollection(
        Collection $prompts,
        array $steps,
        DocumentScope $scope,
        ?Prompt $preferredCandidate = null,
    ): Collection {
        $stepValues = array_map(static fn (PromptStep $step): string => $step->value, $steps);
        $allowedScopes = array_values(array_unique([$scope->key(), DocumentTypeScope::Any->value]));

        $latestPerKey = $prompts
            ->filter(static fn (Prompt $prompt): bool => in_array($prompt->step, $stepValues, true)
                && in_array($prompt->scope_key, $allowedScopes, true))
            ->groupBy('key')
            ->map(static fn (Collection $group): ?Prompt => $group
                ->sortByDesc(static fn (Prompt $prompt): array => [
                    $prompt->scope_key === $scope->key() ? 1 : 0,
                    $prompt->version,
                    $prompt->id ?? 0,
                    $preferredCandidate !== null && $prompt === $preferredCandidate ? 1 : 0,
                ])
                ->first())
            ->filter(static fn (?Prompt $prompt): bool => $prompt !== null);

        /** @var Collection<int, Prompt> $latestPerKey */

        return $latestPerKey
            ->sortBy([
                static fn (Prompt $a, Prompt $b): int => array_search($a->step, $stepValues, true) <=> array_search($b->step, $stepValues, true),
                static fn (Prompt $a, Prompt $b): int => $a->priority <=> $b->priority,
                static fn (Prompt $a, Prompt $b): int => strcmp($a->key, $b->key),
            ])
            ->values();
    }

    public function findVersion(string $scopeKey, string $key, int $version): ?Prompt
    {
        return Prompt::on($this->options->connection)
            ->where('scope_key', $scopeKey)
            ->where('key', $key)
            ->where('version', $version)
            ->first();
    }

    /** @return Collection<int, Prompt> */
    public function activeProtected(): Collection
    {
        return Prompt::on($this->options->connection)
            ->where('is_protected', true)
            ->where('is_active', true)
            ->get();
    }
}
