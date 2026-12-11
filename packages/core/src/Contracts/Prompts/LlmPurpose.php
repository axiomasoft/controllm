<?php

declare(strict_types=1);

namespace ControLlm\Contracts\Prompts;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Purpose carrier for LLM calls and routing policies.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface LlmPurpose
{
    public string $value { get; }

    public function defaultTemperature(): float;
}
