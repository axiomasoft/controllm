<?php

declare(strict_types=1);

namespace ControLlm\Contracts\Routing;

use ControLlm\Domain\Enums\PurposeAliasContext;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface PurposeAliasResolver
{
    /**
     * Returns canonical purpose string or `null` if the alias is not owned by this resolver.
     * Must be idempotent: `canonical(canonical(x)) === canonical(x)`.
     */
    public function canonicalPurpose(string $purpose, PurposeAliasContext $context): ?string;
}
