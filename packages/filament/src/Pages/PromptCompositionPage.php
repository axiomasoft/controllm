<?php

declare(strict_types=1);

namespace ControLlm\Filament\Pages;

use BackedEnum;
use ControLlm\Application\Prompts\PromptComposer;
use ControLlm\Contracts\Prompts\DocumentScope;
use ControLlm\Contracts\Prompts\PromptScopeRegistry;
use ControLlm\Contracts\Prompts\PromptStep;
use ControLlm\Domain\Dto\Prompt\ComposedPrompt;
use ControLlm\Domain\Enums\DocumentTypeScope;
use ControLlm\Filament\ControLlmPlugin;
use ControLlm\Filament\Internal\ControLlmSurfaceGate;
use ControLlm\Infrastructure\Eloquent\Prompt;
use ControLlm\Infrastructure\Repositories\PromptReadRepository;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Override;
use Packman\Attributes\Api;
use Packman\Panels\Data\Subjects\SubjectNode;
use UnitEnum;

/**
 * Displays the composed RULES portion of PromptComposer without runtime schema blocks.
 */
#[Api(since: '1.0')]
final class PromptCompositionPage extends Page
{
    #[Override]
    protected static ?string $slug = 'prompt-composition';

    #[Override]
    protected static ?int $navigationSort = 20;

    #[Override]
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    #[Override]
    protected string $view = 'controllm::pages.prompt-composition-page';

    public string $documentType = DocumentTypeScope::Any->value;

    public string $step = 'global';

    #[Override]
    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return ControLlmPlugin::get()->getPromptNavigationGroup();
    }

    #[Override]
    public static function getNavigationLabel(): string
    {
        return __('controllm::controllm.prompt_composition.navigation_label');
    }

    #[Override]
    public static function canAccess(): bool
    {
        return ControLlmSurfaceGate::allows('prompt_composition.view');
    }

    public function mount(): void
    {
        abort_unless(self::canAccess(), 403);
    }

    #[Override]
    public function getTitle(): string
    {
        return __('controllm::controllm.prompt_composition.title');
    }

    /** @return array<string, string> */
    public function documentTypeOptions(): array
    {
        return ControLlmPlugin::get()->getPromptScopePresentation()->scopeOptions();
    }

    /** @return array<string, string> */
    public function stepOptions(): array
    {
        return ControLlmPlugin::get()->getPromptScopePresentation()->stepOptionsFor($this->selectedDocumentType());
    }

    public function updatedDocumentType(): void
    {
        abort_unless(self::canAccess(), 403);
        $this->step = $this->defaultStepFor($this->selectedDocumentType());
    }

    public function selectedPromptStep(): PromptStep
    {
        $documentType = $this->selectedDocumentType();
        $options = $this->stepOptions();
        $step = $this->step !== '' && array_key_exists($this->step, $options)
            ? $this->step
            : $this->defaultStepFor($documentType);

        return app(PromptScopeRegistry::class)->promptStepFor($documentType, $step);
    }

    public function composedPrompt(): ComposedPrompt
    {
        return app(PromptComposer::class)->compose(
            step: $this->selectedPromptStep(),
            includeContextProviders: false,
        );
    }

    /** @return Collection<int, Prompt> */
    public function participatingPrompts(): Collection
    {
        $step = $this->selectedPromptStep();

        return app(PromptReadRepository::class)->activeForSteps(
            steps: $step->compositionChain(),
            scope: $step->documentTypeScope(),
        );
    }

    public function subjectInspectionUrl(): ?string
    {
        return ControLlmPlugin::get()->getSubjectLinkResolver()->urlFor(
            new SubjectNode('default', 'prompt_step', $this->selectedPromptStep()->value),
        );
    }

    private function defaultStepFor(DocumentScope $documentType): string
    {
        $options = ControLlmPlugin::get()->getPromptScopePresentation()->stepOptionsFor($documentType);

        return array_key_first($options) ?? 'global';
    }

    private function selectedDocumentType(): DocumentScope
    {
        return app(PromptScopeRegistry::class)->documentType($this->documentType);
    }
}
