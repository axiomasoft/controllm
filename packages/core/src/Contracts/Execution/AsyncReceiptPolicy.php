<?php

declare(strict_types=1);

namespace ControLlm\Contracts\Execution;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Receipt policy extension for asynchronous gateway providers with non-terminal ACK statuses
 * and larger terminal envelope payloads.
 */
#[Spi(kind: SpiKind::Implement, since: '1.1')]
interface AsyncReceiptPolicy extends ReceiptPolicy
{
    public function maxTerminalBodyBytes(): int;

    public function isNonTerminalAsyncStatus(int $httpStatus): bool;
}
