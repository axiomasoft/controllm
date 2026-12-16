<?php

declare(strict_types=1);

namespace ControLlm\Contracts\Metering;

use ControLlm\Domain\Dto\Metering\ModelSpec;
use ControLlm\Domain\Dto\Metering\RateCardSnapshot;
use ControLlm\Domain\Dto\Metering\SignedRateCardSnapshot;
use DateTimeImmutable;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Cryptographic verifier for signed rate card snapshots.
 */
#[Spi(kind: SpiKind::Implement, since: '1.3')]
interface SnapshotVerifier
{
    public function verify(
        SignedRateCardSnapshot $signed,
        ModelSpec $expectedSpec,
        string $expectedCurrency,
        int $expectedCreditScale,
        DateTimeImmutable $now,
    ): RateCardSnapshot;
}
