<?php

declare(strict_types=1);

namespace ControLlm\Application\Prompts;

use ControLlm\Contracts\Prompts\PromptContextProvider;
use ControLlm\Contracts\Prompts\PromptStep;
use ControLlm\Contracts\Prompts\ReusableCorrectionProvider;
use ControLlm\Domain\Dto\Prompt\ComposedPrompt;
use ControLlm\Domain\Enums\DocumentTypeScope;
use ControLlm\Infrastructure\Eloquent\Prompt;
use ControLlm\Infrastructure\Repositories\PromptReadRepository;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use Packman\Attributes\Api;

/**
 * Deterministically composes system prompt instructions from versioned DB prompts,
 * Packman {@see PromptContextProvider} contributors, and reusable operator corrections.
 */
#[Api(since: '1.0')]
final readonly class PromptComposer
{
    /** @param iterable<PromptContextProvider> $contextProviders */
    public function __construct(
        private PromptReadRepository $prompts,
        private iterable $contextProviders = [],
        private ?ReusableCorrectionProvider $corrections = null,
    ) {}

    /**
     * @param  Collection<int, Prompt>|null  $resolvedPrompts
     * @param  array<string, mixed>  $context
     */
    public function compose(
        PromptStep $step,
        bool $includeContextProviders = true,
        ?Collection $resolvedPrompts = null,
        ?Prompt $candidatePrompt = null,
        array $context = [],
        bool $includeCorrections = true,
    ): ComposedPrompt {
        $chain = $step->compositionChain();
        $scope = $step->documentTypeScope();
        $prompts = $resolvedPrompts ?? $this->prompts->activeForSteps($chain, $scope);

        if ($candidatePrompt !== null) {
            $stepValues = array_map(static fn (PromptStep $chainStep): string => $chainStep->value, $chain);
            if (! in_array($candidatePrompt->step, $stepValues, true)) {
                throw new InvalidArgumentException("Candidate prompt '{$candidatePrompt->key}' step '{$candidatePrompt->step}' is incompatible with step '{$step->value}'.");
            }

            $allowedScopes = array_values(array_unique([$scope->key(), DocumentTypeScope::Any->value]));
            if (! in_array($candidatePrompt->scope_key, $allowedScopes, true)) {
                throw new InvalidArgumentException("Candidate prompt '{$candidatePrompt->key}' scope_key '{$candidatePrompt->scope_key}' is incompatible with scope '{$scope->key()}'.");
            }

            $candidateId = $candidatePrompt->getKey();
            $prompts = $prompts
                ->reject(static fn (Prompt $prompt): bool => $candidateId !== null && $prompt->getKey() === $candidateId)
                ->push($candidatePrompt);

            $prompts = $this->prompts->resolveFromCollection($prompts, $chain, $scope, $candidatePrompt);
        }

        $parts = [];

        $rulesContent = $prompts->pluck('content')->implode("\n\n---\n\n");
        if ($rulesContent !== '') {
            $parts[] = $rulesContent;
        }

        if ($includeContextProviders) {
            foreach ($this->contextProviders as $provider) {
                $rendered = $provider->render($scope, $step, $context);
                if (is_string($rendered) && trim($rendered) !== '') {
                    $parts[] = trim($rendered);
                }
            }
        }

        if ($includeCorrections && $this->corrections !== null && $scope->key() !== DocumentTypeScope::Any->value) {
            $hints = $this->corrections->hintsForDocumentType($scope->key());
            if ($hints !== []) {
                $correctionLines = array_map(static fn (string $hint): string => "- {$hint}", $hints);
                $parts[] = "Reusable operator corrections:\n".implode("\n", $correctionLines);
            }
        }

        $systemPart = implode("\n\n---\n\n", $parts);

        return new ComposedPrompt(
            systemPart: $systemPart,
            rulesHash: hash('sha256', $systemPart),
            promptVersionSet: $prompts
                ->mapWithKeys(static fn (Prompt $prompt): array => [$prompt->key => $prompt->version])
                ->all(),
        );
    }
}
