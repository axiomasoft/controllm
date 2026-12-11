<?php

declare(strict_types=1);

namespace ControLlm\Contracts\Prompts;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface PromptScopeRegistry
{
    public function documentType(string $value): DocumentScope;

    public function promptStepFor(DocumentScope $documentType, string $value): PromptStep;

    /** @return list<DocumentScope> */
    public function scopes(): array;
}
