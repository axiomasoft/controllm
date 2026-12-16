<?php

declare(strict_types=1);

namespace ControLlm\Contracts\Metering;

use ControLlm\Domain\Dto\Metering\NormalizedUsage;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Settlement ingest port for provider-confirmed usage receipts.
 */
#[Spi(kind: SpiKind::Implement, since: '1.3')]
interface IngestPort
{
    /** @return array{idempotency_key: string, state: string, debit_minor: string, debt_minor: string, currency: string, billing_period: string} */
    public function settle(string $reservationId, NormalizedUsage $usage, bool $partial = false): array;
}
