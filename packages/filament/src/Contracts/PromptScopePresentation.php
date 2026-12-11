<?php

declare(strict_types=1);

namespace ControLlm\Filament\Contracts;

use ControLlm\Contracts\Prompts\DocumentScope;
use ControLlm\Contracts\Prompts\PromptStep;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Presentation adapter for host-registered prompt scopes and steps in Filament UI.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface PromptScopePresentation
{
    public function documentTypeLabel(DocumentScope $scope): string;

    public function promptStepLabel(PromptStep $step): string;

    /** @return array<string, string> */
    public function scopeOptions(): array;

    /** @return array<string, string> */
    public function stepOptionsFor(DocumentScope $scope): array;
}
