<?php

declare(strict_types=1);

namespace ControLlm\Application\Execution;

use ControLlm\Application\Cache\ProviderAssetManager;
use ControLlm\Configuration\ControLlmOptions;
use ControLlm\Contracts\Transport\ProviderSendGate;
use ControLlm\Domain\Dto\Requests\AuthorizedProviderOperation;
use ControLlm\Domain\Dto\Requests\GenerationResponse;
use ControLlm\Domain\Dto\Requests\VerifiedReceipt;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Domain\Enums\ProviderSendDenial;
use ControLlm\Domain\Enums\ReceiptOutcome;
use ControLlm\Errors\OperationDenied;
use ControLlm\Infrastructure\Repositories\Request\RequestRepository;
use Illuminate\Support\Facades\DB;
use Packman\Attributes\Api;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Financial/transport execution coordinator; domain schema parsing and publication live outside ControLlm.
 */
#[Api(since: '1.0')]
final readonly class StructuredCallExecutor
{
    public function __construct(
        private RequestLedger $ledger,
        private RequestRepository $requests,
        private ProviderAssetManager $assets,
        private ?ProviderCodecs $codecs = null,
        private ?LoggerInterface $logger = null,
        private ControLlmOptions $options = new ControLlmOptions,
    ) {}

    /** Pure compilation uses the same ControLlm-owned adapter as response decoding. */
    public function compileGeneration(ProviderOperationPlan $plan, string $origin): ProviderWireRequest
    {
        return $this->codecs()->for($plan->context->provider)->compileGeneration($plan, $origin);
    }

    /** The active structured transport's codec stays inside ControLlm. */
    public function decodeGeneration(VerifiedReceipt $receipt): GenerationResponse
    {
        if ($receipt->call->purpose !== OperationPurpose::Generate || $receipt->assessment->outcome !== ReceiptOutcome::Success) {
            throw new OperationDenied('successful_generation_receipt_required');
        }

        return $this->codecs()->for($receipt->call->context->provider)->decodeGeneration($receipt);
    }

    public function execute(
        AuthorizedProviderOperation $operation,
        ProviderWireRequest $wire,
        ?ProviderSendGate $gate,
        bool $deferAssetRestore = false,
    ): ProviderTransportOutcome|SendClaimResult {
        if ($gate === null) {
            return new SendClaimResult(null, ProviderSendDenial::Unsupported);
        }
        if ($wire->assetKey !== null && ! $this->requests->get($operation->physicalCallId)->claimed
            && in_array($wire->operation->identity->purpose, [OperationPurpose::FileUpload, OperationPurpose::CacheCreate, OperationPurpose::CacheRefresh], true)) {
            $this->assets->claim($wire->assetKey, $operation->physicalCallId, $wire);
        }

        $outcome = (new ProviderDispatch($this->requests, $this->options))->send($operation, $wire, $gate);
        if ($outcome instanceof SendClaimResult) {
            return $outcome;
        }

        $db = DB::connection($this->options->connection);

        try {
            if ($outcome->status !== null && ($body = $outcome->body()) !== null) {
                try {
                    $receipt = $this->ledger->capture($this->requests->get($operation->physicalCallId), $outcome->status, $body, $outcome->headers);
                    if (! $deferAssetRestore && $wire->assetKey !== null && $receipt->assessment->outcome === ReceiptOutcome::Success) {
                        $this->assets->restore($wire->assetKey, $receipt);
                    }
                } catch (Throwable $captureFailure) {
                    try {
                        $this->logger?->warning('process.llm_receipt_capture_failed', [
                            'physical_call_id' => $operation->physicalCallId,
                            'http_status' => $outcome->status,
                            'body_bytes' => strlen($body),
                            'exception' => $captureFailure::class,
                        ]);
                    } catch (Throwable) {
                    }
                    try {
                        $db->transaction(fn () => $this->requests->interruptLocked($this->requests->get($operation->physicalCallId)));
                    } catch (Throwable $interruptFailure) {
                        try {
                            $this->logger?->warning('process.dependency_unavailable', [
                                'dependency' => 'database',
                                'exception' => $interruptFailure::class,
                            ]);
                        } catch (Throwable) {
                        }
                    }

                    throw $captureFailure;
                }
            } else {
                try {
                    $this->logger?->warning('process.llm_transport_without_receipt', [
                        'physical_call_id' => $operation->physicalCallId,
                        'failure' => $outcome->failure?->value,
                        'curl_code' => $outcome->curlCode,
                        'wire_bytes' => $outcome->wireBytes,
                        'pre_send_failure' => $outcome->isPreSendFailure(),
                    ]);
                } catch (Throwable) {
                }

                $provedNotSent = $outcome->hasPositivePreSendProof();

                $db->transaction(fn () => $this->requests->interruptLocked(
                    $this->requests->get($operation->physicalCallId),
                    provedNotSent: $provedNotSent,
                    transport: $outcome,
                ));
            }
        } finally {
            try {
                $gate->recordTransportOutcome($operation->physicalCallId, $outcome);
            } catch (Throwable) {
                // Never turn a recorded paid receipt into a resend because optional observation failed.
            }
        }

        return $outcome;
    }

    private function codecs(): ProviderCodecs
    {
        return $this->codecs ?? ProviderCodecs::default($this->options->wire);
    }
}
