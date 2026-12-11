<?php

declare(strict_types=1);

namespace ControLlm\Application\Execution;

use ControLlm\Contracts\Transport\PreparedTransport;
use ControLlm\Domain\Enums\ProviderSendDenial;
use DateTimeImmutable;
use InvalidArgumentException;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class SendClaimResult
{
    public function __construct(
        public ?PreparedTransport $transport,
        public ?ProviderSendDenial $denial,
        public ?DateTimeImmutable $retryAt = null,
    ) {
        if (($transport === null) === ($denial === null)) {
            throw new InvalidArgumentException('Claim grants one transport or a denial.');
        }
    }
}
