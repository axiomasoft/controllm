<?php

declare(strict_types=1);

namespace ControLlm\Contracts\Transport;

use ControLlm\Application\Execution\ProviderTransportOutcome;
use ControLlm\Application\Execution\ProviderWireRequest;
use ControLlm\Application\Execution\SendClaimResult;
use ControLlm\Domain\Dto\Requests\AuthorizedProviderOperation;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface ProviderSendGate
{
    public function claimSend(
        AuthorizedProviderOperation $operation,
        ProviderWireRequest $wire,
    ): SendClaimResult;

    public function recordTransportOutcome(
        string $physicalCallId,
        ProviderTransportOutcome $outcome,
    ): void;
}
