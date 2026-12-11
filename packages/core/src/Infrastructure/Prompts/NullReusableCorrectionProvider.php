<?php

declare(strict_types=1);

namespace ControLlm\Infrastructure\Prompts;

use ControLlm\Contracts\Prompts\ReusableCorrectionProvider;
use Override;
use Packman\Attributes\Internal;

/**
 * Default empty correction provider when the host has no operator correction hints store.
 *
 * @internal
 */
#[Internal]
final readonly class NullReusableCorrectionProvider implements ReusableCorrectionProvider
{
    #[Override]
    public function hintsForDocumentType(string $scopeKey): array
    {
        return [];
    }
}
