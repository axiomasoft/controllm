<?php

declare(strict_types=1);

namespace ControLlm\Application\Prompts;

use ControLlm\Application\Execution\ReceiptStore;
use ControLlm\Domain\Dto\Reporting\StoredPayload;
use ControLlm\Errors\ReceiptUnavailable;
use ControLlm\Infrastructure\Eloquent\LlmCall;
use ControLlm\Infrastructure\Repositories\Request\RequestRepository;
use Packman\Attributes\Api;

/**
 * Authorized UI read of verified provider receipt bodies, never of receipt ownership envelopes.
 */
#[Api(since: '1.0')]
final readonly class LlmPayloadReader
{
    private const int MAX_DISPLAY_BYTES = 262_144;

    public function __construct(
        private RequestRepository $requests,
        private ReceiptStore $receipts,
    ) {}

    public function receipt(LlmCall $call): StoredPayload
    {
        if ($call->receipt_state !== 'verified' || $call->receipt_key === null) {
            return StoredPayload::absent();
        }

        try {
            $verified = $this->receipts->inspect($this->requests->get($call->physical_call_id));
        } catch (ReceiptUnavailable) {
            return StoredPayload::unavailable();
        }

        if ($verified === null) {
            return StoredPayload::unavailable();
        }

        return StoredPayload::content(
            substr($verified->body, 0, self::MAX_DISPLAY_BYTES),
            strlen($verified->body) > self::MAX_DISPLAY_BYTES,
        );
    }
}
