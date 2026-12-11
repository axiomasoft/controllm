<?php

declare(strict_types=1);

namespace ControLlm\ProxymaBridge\Transport;

use Closure;
use ControLlm\Application\Execution\ProviderTransportOutcome;
use ControLlm\Application\Execution\ProviderWireRequest;
use ControLlm\Application\Execution\SendClaimResult;
use ControLlm\Configuration\ControLlmOptions;
use ControLlm\Contracts\Transport\ProviderSendGate;
use ControLlm\Domain\Dto\Requests\AuthorizedProviderOperation;
use ControLlm\Domain\Enums\ProviderSendDenial;
use ControLlm\Domain\Enums\ProviderTransportFailure;
use ControLlm\Errors\OperationDenied;
use ControLlm\Infrastructure\Repositories\Request\RequestRepository;
use ControLlm\ProxymaBridge\Contracts\ProxymaSendLockCoordinator;
use ControLlm\ProxymaBridge\Proof\ProxymaDispatchProofVerifier;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use Override;
use Packman\Attributes\Api;
use Proxyma\Contracts\Execution\Completion;
use Proxyma\Contracts\Execution\PhysicalTransport;
use Proxyma\Domain\Execution\AttemptResult;
use Proxyma\Domain\Execution\AuthorizedWireRequest;
use Proxyma\Domain\Execution\ContentHash;
use Proxyma\Domain\Execution\TransportFailure;
use Proxyma\Domain\Execution\Uuid;
use Proxyma\Domain\Policy\TenantKey;

/**
 * Joint financial + Proxyma send gate coordinating lock-ordered claims and completion recording.
 */
#[Api(since: '1.0')]
final readonly class ProxymaSendGate implements ProviderSendGate
{
    /**
     * @param  null|Closure(AuthorizedProviderOperation, ProviderWireRequest): AuthorizedWireRequest  $claimAuthorizer
     */
    public function __construct(
        private RequestRepository $requests,
        private Completion $completion,
        private PhysicalTransport $physicalTransport,
        private ProxymaDispatchProofVerifier $proofVerifier,
        private ProxymaSendLockCoordinator $lockCoordinator,
        private ControLlmOptions $options = new ControLlmOptions,
        private ?Closure $claimAuthorizer = null,
        private ?TenantKey $tenant = null,
    ) {}

    #[Override]
    public function claimSend(AuthorizedProviderOperation $operation, ProviderWireRequest $wire): SendClaimResult
    {
        if (DB::connection($this->options->connection)->transactionLevel() !== 0) {
            throw new LogicException('Provider send gate cannot claim inside an active transaction.');
        }

        try {
            $authorized = $this->lockCoordinator->runJointClaimTransaction(
                $operation->physicalCallId,
                function () use ($operation, $wire): ?AuthorizedWireRequest {
                    $call = $this->requests->get($operation->physicalCallId);
                    if ($call->inputHash !== $wire->operation->identity->inputHash
                        || $call->recipeHash !== $wire->operation->identity->recipeHash) {
                        throw new OperationDenied('sealed_wire_conflict');
                    }

                    if (! $this->requests->claimFinancialLocked($operation, $wire->fingerprint)) {
                        return null;
                    }

                    if ($this->claimAuthorizer === null) {
                        throw new OperationDenied('proxyma_claim_authorizer_missing');
                    }

                    return ($this->claimAuthorizer)($operation, $wire);
                },
            );
        } catch (OperationDenied $denied) {
            return new SendClaimResult(null, self::mapDenial($denied->getMessage()));
        }

        if ($authorized === null) {
            return new SendClaimResult(null, ProviderSendDenial::AlreadyClaimed);
        }

        return new SendClaimResult(
            new ProxymaPreparedTransport(
                request: $authorized,
                expected: $wire,
                physicalCallId: $operation->physicalCallId,
                latestStartNs: $authorized->latestStartMonotonicNs,
                sink: $this->physicalTransport,
                canStart: static fn (): bool => true,
                proofVerifier: $this->proofVerifier,
                tenant: $this->tenant,
                connection: $this->options->connection,
            ),
            null,
        );
    }

    #[Override]
    public function recordTransportOutcome(string $physicalCallId, ProviderTransportOutcome $outcome): void
    {
        try {
            $physicalAttemptId = Uuid::fromString($physicalCallId);
        } catch (InvalidArgumentException) {
            return;
        }

        $call = $this->requests->get($physicalCallId);
        try {
            $operationId = Uuid::fromString($call->authorization->logicalRequestId);
        } catch (InvalidArgumentException) {
            $operationId = $physicalAttemptId;
        }

        $result = $outcome->transportAttachment instanceof AttemptResult
            ? $outcome->transportAttachment
            : AttemptResult::failed(self::mapFailure($outcome->failure));

        $body = $outcome->body();
        $receiptDigest = $body !== null ? ContentHash::of($body) : null;

        $this->completion->record($operationId, $physicalAttemptId, $result, $receiptDigest);
    }

    private static function mapDenial(string $code): ProviderSendDenial
    {
        return match ($code) {
            'already_claimed' => ProviderSendDenial::AlreadyClaimed,
            'sealed_wire_conflict', 'wire_mismatch' => ProviderSendDenial::WireMismatch,
            'paused', 'billing_group_balance_exhausted', 'account_balance_exhausted', 'account_spend_limit_exceeded' => ProviderSendDenial::Paused,
            'account_cooldown' => ProviderSendDenial::TargetCooldown,
            'account_unknown_hold', 'account_exposure_hold' => ProviderSendDenial::PolicyReview,
            'authorization_revoked', 'financial_reservation_not_active', 'consumer_operation_drift' => ProviderSendDenial::Revoked,
            default => ProviderSendDenial::Configuration,
        };
    }

    private static function mapFailure(?ProviderTransportFailure $failure): TransportFailure
    {
        return match ($failure) {
            ProviderTransportFailure::Connection => TransportFailure::Connect,
            ProviderTransportFailure::ProxyConnect => TransportFailure::ProxyConnect,
            ProviderTransportFailure::Tls => TransportFailure::Tls,
            ProviderTransportFailure::Timeout => TransportFailure::Timeout,
            ProviderTransportFailure::Truncated => TransportFailure::Truncated,
            ProviderTransportFailure::Deadline => TransportFailure::Cancelled,
            default => TransportFailure::Protocol,
        };
    }
}
