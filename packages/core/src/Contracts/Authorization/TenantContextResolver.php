<?php

declare(strict_types=1);

namespace ControLlm\Contracts\Authorization;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface TenantContextResolver
{
    public function currentTenantKey(): string;
}
