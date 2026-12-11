<?php

declare(strict_types=1);

namespace ControLlm\Filament\Contracts;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Panels\Data\Subjects\SubjectNode;

/**
 * Resolves host-owned URLs for subject nodes displayed in ControLlm Filament surfaces.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface SubjectLinkResolver
{
    public function urlFor(SubjectNode $node): ?string;
}
