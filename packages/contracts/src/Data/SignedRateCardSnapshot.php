<?php

declare(strict_types=1);

namespace ControLLM\Contracts\Data;

use DateTimeImmutable;

final readonly class SignedRateCardSnapshot
{
    public function __construct(
        public string $issuerId,
        public string $issuerKeyId,
        public DateTimeImmutable $issuedAt,
        public DateTimeImmutable $validUntil,
        public string $snapshotSha256,
        public string $canonicalSnapshotJson,
        public string $signatureBase64,
    ) {}
}
