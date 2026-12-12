<?php

declare(strict_types=1);

namespace ControLlm\Domain\Dto\Requests;

use Illuminate\Support\Str;
use InvalidArgumentException;
use Packman\Attributes\Api;

/** Allocate before a retryable transaction; no external identity changes during SQL retry. */
#[Api(since: '1.0')]
final readonly class ProviderOperationIds
{
    public function __construct(
        public string $logicalRequestId,
        public string $physicalCallId,
        public string $reservationId,
        public string $authorizationToken,
        public string $receiptId,
    ) {
        foreach ([$logicalRequestId, $physicalCallId, $reservationId, $authorizationToken, $receiptId] as $id) {
            if (! Str::isUuid($id)) {
                throw new InvalidArgumentException('Invalid provider operation UUID.');
            }
        }
    }

    public static function allocate(): self
    {
        return new self((string) Str::uuid(), (string) Str::uuid(), (string) Str::uuid(), (string) Str::uuid(), (string) Str::uuid());
    }
}
