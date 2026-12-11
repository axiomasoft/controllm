<?php

declare(strict_types=1);

namespace ControLlm\Contracts\Prompts;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Step carrier for system-prompt composition (`prompts.step`).
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface PromptStep
{
    public string $value { get; }

    /** @return list<PromptStep> */
    public function compositionChain(): array;

    public function documentTypeScope(): DocumentScope;
}
