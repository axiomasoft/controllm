<?php

declare(strict_types=1);

namespace ControLlm\Contracts\Metering;

use ControLlm\Domain\Dto\Metering\RateCardSnapshot;
use ControLlm\Domain\Dto\Metering\SignedRateCardSnapshot;
use DateTimeImmutable;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use SensitiveParameter;

/**
 * Cryptographic signer for immutable rate card snapshots.
 */
#[Spi(kind: SpiKind::Implement, since: '1.3')]
interface SnapshotSigner
{
    public function sign(
        RateCardSnapshot $snapshot,
        string $issuerId,
        string $issuerKeyId,
        #[SensitiveParameter] string $secretKeyBase64,
        DateTimeImmutable $issuedAt,
    ): SignedRateCardSnapshot;
}
