<?php

declare(strict_types=1);

namespace ControLlm\Contracts\Security;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface CredentialResolver
{
    public function resolve(?string $credentialKey): ?string;
}
