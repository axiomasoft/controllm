<?php

declare(strict_types=1);

namespace ControLlm\ProxymaBridge\Contracts;

use Closure;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Coordinates the host-ordered joint database transaction for financial and Proxyma send claims.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface ProxymaSendLockCoordinator
{
    /**
     * Executes the joint lock transaction (e.g. Owner -> Finance -> Proxyma ClaimSend).
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function runJointClaimTransaction(string $physicalCallId, Closure $callback): mixed;
}
