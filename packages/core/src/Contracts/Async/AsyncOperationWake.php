<?php

declare(strict_types=1);

namespace ControLlm\Contracts\Async;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Hexagonal port for waking waiting host work from an inbound async completion callback
 * inside an active database transaction.
 */
#[Spi(kind: SpiKind::Implement, since: '1.1')]
interface AsyncOperationWake
{
    public function wakeForPhysicalCall(string $physicalCallId): bool;
}
