<?php

declare(strict_types=1);

namespace ControLlm\Infrastructure\Billing;

use ControLlm\Contracts\Billing\SpendScopeResolver;
use Override;
use Packman\Attributes\Internal;

/**
 * Default null spend-scope resolver when host provides scope keys explicitly or uses global limits only.
 *
 * @internal
 */
#[Internal]
final readonly class NullSpendScopeResolver implements SpendScopeResolver
{
    #[Override]
    public function resolveScopeKey(mixed $subject): ?string
    {
        return null;
    }
}
