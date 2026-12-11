<?php

declare(strict_types=1);

namespace ControLlm\Contracts\AgentHub;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface AgentHubCatalogTransport
{
    /** @return array<string, mixed> */
    public function fetchCatalog(string $connectionId): array;
}
