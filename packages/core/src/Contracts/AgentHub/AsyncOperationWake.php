<?php

declare(strict_types=1);

namespace ControLlm\Contracts\AgentHub;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Hexagonal port for waking waiting host work from an inbound AgentHub webhook
 * inside an active database transaction.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface AsyncOperationWake
{
    public function wakeForPhysicalCall(string $physicalCallId): bool;
}
