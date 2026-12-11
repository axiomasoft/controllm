<?php

declare(strict_types=1);

namespace ControLlm\ProxymaBridge\Proof;

use Packman\Attributes\Api;
use Proxyma\Contracts\Execution\AttemptProofQueries;
use Proxyma\Domain\Execution\Uuid;
use Proxyma\Domain\Policy\TenantKey;
use Throwable;

/**
 * Fail-closed dispatch refusal verifier backed exclusively by Proxyma's public AttemptProofQueries SPI.
 */
#[Api(since: '1.0')]
final readonly class ProxymaDispatchProofVerifier
{
    public function __construct(
        private AttemptProofQueries $proofs,
    ) {}

    public function isDispatchRefusedNotSent(TenantKey $tenant, Uuid $operationId, Uuid $physicalAttemptId): bool
    {
        try {
            return $this->proofs->isDispatchRefusedNotSent($tenant, $operationId, $physicalAttemptId);
        } catch (Throwable) {
            return false;
        }
    }

    public function hasAuthorizedAttempt(TenantKey $tenant, Uuid $physicalAttemptId): bool
    {
        try {
            return $this->proofs->hasAuthorizedAttempt($tenant, $physicalAttemptId);
        } catch (Throwable) {
            return false;
        }
    }

    public function isPermitReservedUnclaimed(TenantKey $tenant, Uuid $permitId): bool
    {
        try {
            return $this->proofs->isPermitReservedUnclaimed($tenant, $permitId);
        } catch (Throwable) {
            return false;
        }
    }
}
