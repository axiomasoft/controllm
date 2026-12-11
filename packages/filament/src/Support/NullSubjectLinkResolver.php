<?php

declare(strict_types=1);

namespace ControLlm\Filament\Support;

use ControLlm\Filament\Contracts\SubjectLinkResolver;
use Override;
use Packman\Attributes\Api;
use Packman\Panels\Data\Subjects\SubjectNode;

/**
 * Default no-op SubjectLinkResolver returning null for all subject nodes.
 */
#[Api(since: '1.0')]
final readonly class NullSubjectLinkResolver implements SubjectLinkResolver
{
    #[Override]
    public function urlFor(SubjectNode $node): ?string
    {
        return null;
    }
}
