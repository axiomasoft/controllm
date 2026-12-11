<?php

declare(strict_types=1);

namespace ControLlm\Contracts\Prompts;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Consumer-owned document or scope type; the provider layer only compares its opaque key.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface DocumentScope
{
    public function key(): string;
}
