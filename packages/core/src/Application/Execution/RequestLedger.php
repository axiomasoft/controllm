<?php

declare(strict_types=1);

namespace ControLlm\Application\Execution;

use ControLlm\Configuration\ControLlmOptions;
use ControLlm\Contracts\Execution\AsyncReceiptPolicy;
use ControLlm\Domain\Dto\Requests\AuthorizedProviderOperation;
use ControLlm\Domain\Dto\Requests\ProviderCall;
use ControLlm\Domain\Dto\Requests\ProviderOperationIds;
use ControLlm\Domain\Dto\Requests\RequestIdentity;
use ControLlm\Domain\Dto\Requests\VerifiedReceipt;
use ControLlm\Domain\Enums\ReceiptOutcome;
use ControLlm\Errors\OperationDenied;
use ControLlm\Infrastructure\Repositories\Request\RequestRepository;
use Illuminate\Support\Facades\DB;
use Packman\Attributes\Api;

/**
 * Consumer supplies its transaction/locks; late factual capture deliberately needs no work lease.
 */
#[Api(since: '1.0')]
final readonly class RequestLedger
{
    public function __construct(
        private RequestRepository $requests,
        private ReceiptStore $receipts,
        private ControLlmOptions $options = new ControLlmOptions,
    ) {}

    public function authorize(
        ProviderOperationPlan $plan,
        string $attempt,
        int $generation,
        string $periodId,
        ProviderOperationIds $ids,
        ?ProviderWireRequest $wire = null,
        ?string $spendScopeKey = null,
    ): AuthorizedProviderOperation {
        return $this->requests->authorize($plan, $attempt, $generation, $periodId, $ids, $wire, $spendScopeKey);
    }

    /** @param array<string, string|list<string>> $headers */
    public function capture(ProviderCall $call, int $status, string $body, array $headers = []): VerifiedReceipt
    {
        $policies = $this->receipts->policies();
        if ($policies->has($call->context->provider)) {
            $policy = $policies->for($call->context->provider);
            if ($policy instanceof AsyncReceiptPolicy && $policy->isNonTerminalAsyncStatus($status)) {
                throw new OperationDenied('async_ack_is_not_terminal_receipt');
            }
        }
        $receipt = $this->receipts->put($call, $status, $body, $headers);
        DB::connection($this->options->connection)->transaction(fn () => $this->requests->acceptReceiptLocked($receipt));

        return $receipt;
    }

    public function replay(ProviderCall $original, string $commandId, string $actor, string $reason): RequestIdentity
    {
        $receipt = $this->receipts->inspect($original);
        if ($receipt !== null && $receipt->assessment->outcome !== ReceiptOutcome::Unknown) {
            throw new OperationDenied('replay_requires_missing_receipt');
        }

        return $this->requests->replay($original, $commandId, $actor, $reason);
    }
}
