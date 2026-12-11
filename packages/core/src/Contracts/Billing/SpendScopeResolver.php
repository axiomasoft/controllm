<?php

declare(strict_types=1);

namespace ControLlm\Contracts\Billing;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface SpendScopeResolver
{
    public function resolveScopeKey(mixed $subject): ?string;
}
