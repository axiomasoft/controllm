<?php

declare(strict_types=1);

namespace ControLlm\Domain\Dto\Requests;

use Packman\Attributes\Api;

/** Constructed after immutable object and exact operation identity verification outside DB locks. */
#[Api(since: '1.0')]
final readonly class VerifiedReceipt
{
    public function __construct(public ProviderCall $call, public string $hash, public int $status, public string $body, public ReceiptAssessment $assessment) {}
}
