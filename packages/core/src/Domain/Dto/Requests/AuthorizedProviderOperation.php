<?php

declare(strict_types=1);

namespace ControLlm\Domain\Dto\Requests;

use Packman\Attributes\Api;
/** Provisional financial authorization. The joint gate alone may grant transport. */
#[Api(since: '1.0')]
final readonly class AuthorizedProviderOperation
{
    public function __construct(
        public string $logicalRequestId,
        public string $physicalCallId,
        public int $requestEpoch,
        public string $sendAuthorizationToken,
        public string $ownerAttemptId,
        public int $ownerWorkGeneration,
        public string $reservationId,
    ) {}
}
