<?php

declare(strict_types=1);

namespace ControLlm\Filament\Support;

use ControLlm\Contracts\Prompts\DocumentScope;
use ControLlm\Contracts\Prompts\PromptScopeRegistry;
use ControLlm\Contracts\Prompts\PromptStep;
use ControLlm\Domain\Enums\DocumentTypeScope;
use ControLlm\Filament\Contracts\PromptScopePresentation;
use Override;
use Packman\Attributes\Api;
use Throwable;

/**
 * Default PromptScopePresentation backed by ControLlm's PromptScopeRegistry.
 */
#[Api(since: '1.0')]
final readonly class DefaultPromptScopePresentation implements PromptScopePresentation
{
    public function __construct(
        private PromptScopeRegistry $registry,
    ) {}

    #[Override]
    public function documentTypeLabel(DocumentScope $scope): string
    {
        if ($scope->key() === DocumentTypeScope::Any->value) {
            $label = __('controllm::controllm.prompt_composition.any_document');

            return is_string($label) ? $label : 'Any';
        }

        return $scope->key();
    }

    #[Override]
    public function promptStepLabel(PromptStep $step): string
    {
        return $step->value;
    }

    /** @return array<string, string> */
    #[Override]
    public function scopeOptions(): array
    {
        $options = [
            DocumentTypeScope::Any->value => $this->documentTypeLabel(DocumentTypeScope::Any),
        ];

        foreach ($this->registry->scopes() as $scope) {
            $options[$scope->key()] = $this->documentTypeLabel($scope);
        }

        return $options;
    }

    /** @return array<string, string> */
    #[Override]
    public function stepOptionsFor(DocumentScope $scope): array
    {
        $options = [];
        foreach (['global', 'routing', 'triage', 'extract', 'verify', 'repair'] as $candidate) {
            try {
                $step = $this->registry->promptStepFor($scope, $candidate);
                $options[$step->value] = $this->promptStepLabel($step);
            } catch (Throwable) {
                continue;
            }
        }

        return $options;
    }
}
