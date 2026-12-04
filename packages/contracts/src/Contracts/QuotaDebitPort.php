<?php

declare(strict_types=1);

namespace ControLLM\Contracts\Contracts;

use DateTimeImmutable;

interface QuotaDebitPort
{
    public function reserve(
        string $scopeKey,
        string $reservationId,
        string $operationId,
        string $amountMinor,
        DateTimeImmutable $leaseExpiresAt,
    ): bool;

    public function capture(
        string $scopeKey,
        string $reservationId,
        string $operationId,
        string $capturedMinor,
    ): void;

    public function release(
        string $scopeKey,
        string $reservationId,
        string $operationId,
        string $reason,
    ): void;
}
