<?php

declare(strict_types=1);

namespace ControLlm\Application\Execution;

use ControLlm\Configuration\ControLlmOptions;
use ControLlm\Contracts\Transport\ProviderSendGate;
use ControLlm\Domain\Dto\Requests\AuthorizedProviderOperation;
use ControLlm\Domain\Enums\ProviderSendDenial;
use ControLlm\Errors\DispatchWindowExpiredException;
use ControLlm\Infrastructure\Repositories\Request\RequestRepository;
use Illuminate\Support\Facades\DB;
use Packman\Attributes\Api;
use Throwable;

/**
 * Coordinates claimSend() -> sendOnce() with fail-closed interruption on expiration or transport errors.
 */
#[Api(since: '1.0')]
final readonly class ProviderDispatch
{
    public function __construct(
        private RequestRepository $requests,
        private ControLlmOptions $options = new ControLlmOptions,
    ) {}

    public function send(AuthorizedProviderOperation $operation, ProviderWireRequest $wire, ProviderSendGate $gate): ProviderTransportOutcome|SendClaimResult
    {
        $claim = $gate->claimSend($operation, $wire);
        if ($claim->transport === null) {
            return $claim;
        }

        try {
            return $claim->transport->sendOnce($wire);
        } catch (DispatchWindowExpiredException $expired) {
            $call = $this->requests->get($operation->physicalCallId);
            $proved = $expired->provedNotSent
                && $expired->transportAttemptId === $operation->physicalCallId
                && $call->authorization->sameAuthorityAs($operation)
                && $call->wireFingerprint === $wire->fingerprint
                && $call->context->account === $wire->operation->context->account
                && $call->claimed;

            DB::connection($this->options->connection)->transaction(
                fn () => $this->requests->interruptLocked($call, provedNotSent: $proved),
            );

            return new SendClaimResult(
                null,
                $proved ? ProviderSendDenial::Dependency : ProviderSendDenial::PolicyReview,
            );
        } catch (Throwable $failure) {
            DB::connection($this->options->connection)->transaction(
                fn () => $this->requests->interruptLocked($this->requests->get($operation->physicalCallId)),
            );

            throw $failure;
        }
    }
}
