<?php

declare(strict_types=1);

namespace ControLlm\Contracts\Transport;

use ControLlm\Application\Execution\ProviderTransportOutcome;
use ControLlm\Application\Execution\ProviderWireRequest;
use ControLlm\Errors\DispatchWindowExpiredException;
use LogicException;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface PreparedTransport
{
    /**
     * Executes exactly one physical HTTP send after a successful claimSend(),
     * verifying $wire->fingerprint against the sealed fingerprint.
     *
     * @throws DispatchWindowExpiredException when the dispatch window expired before bytes hit the wire.
     * @throws LogicException on repeated invocation.
     */
    public function sendOnce(ProviderWireRequest $wire): ProviderTransportOutcome;
}
