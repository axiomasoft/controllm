<?php

declare(strict_types=1);

namespace ControLlm\Contracts\Prompts;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Contributes host-specific context sections into composed system prompts.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface PromptContextProvider
{
    public function key(): string;

    /**
     * @param  array<string, mixed>  $context
     */
    public function render(DocumentScope $scope, PromptStep $step, array $context = []): ?string;
}
