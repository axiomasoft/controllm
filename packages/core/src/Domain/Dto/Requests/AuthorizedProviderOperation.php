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

    public function sameAuthorityAs(self $other): bool
    {
        return $this->logicalRequestId === $other->logicalRequestId
            && $this->physicalCallId === $other->physicalCallId
            && $this->requestEpoch === $other->requestEpoch
            && $this->sendAuthorizationToken === $other->sendAuthorizationToken
            && $this->ownerAttemptId === $other->ownerAttemptId
            && $this->ownerWorkGeneration === $other->ownerWorkGeneration
            && $this->reservationId === $other->reservationId;
    }
}
