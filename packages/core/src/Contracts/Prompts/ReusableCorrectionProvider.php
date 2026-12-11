<?php

declare(strict_types=1);

namespace ControLlm\Contracts\Prompts;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Provides reusable operator correction hints to inject into system prompts.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface ReusableCorrectionProvider
{
    /**
     * @return list<string>
     */
    public function hintsForDocumentType(string $scopeKey): array;
}
