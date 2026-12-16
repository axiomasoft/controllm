<?php

declare(strict_types=1);

namespace ControLlm\Domain\Dto\Metering;

use DateTimeImmutable;
use Packman\Attributes\Api;

/**
 * Cryptographically signed rate card envelope with detached Ed25519 signature over canonical transcript.
 */
#[Api(since: '1.3')]
final readonly class SignedRateCardSnapshot
{
    public const string SIGNING_DOMAIN = 'controllm.rate_card_snapshot.v1';

    public function __construct(
        public string $issuerId,
        public string $issuerKeyId,
        public DateTimeImmutable $issuedAt,
        public DateTimeImmutable $validUntil,
        public string $snapshotSha256,
        public string $canonicalSnapshotJson,
        public string $signatureBase64,
    ) {}

    /** @return array{issuer_id: string, issuer_key_id: string, issued_at: string, valid_until: string, snapshot_sha256: string, canonical_snapshot_json: string, signature_base64: string} */
    public function toArray(): array
    {
        return [
            'issuer_id' => $this->issuerId,
            'issuer_key_id' => $this->issuerKeyId,
            'issued_at' => RateCardSnapshot::timestamp($this->issuedAt),
            'valid_until' => RateCardSnapshot::timestamp($this->validUntil),
            'snapshot_sha256' => $this->snapshotSha256,
            'canonical_snapshot_json' => $this->canonicalSnapshotJson,
            'signature_base64' => $this->signatureBase64,
        ];
    }

    public function signingTranscript(): string
    {
        return implode("\n", [
            self::SIGNING_DOMAIN,
            $this->issuerId,
            $this->issuerKeyId,
            RateCardSnapshot::timestamp($this->issuedAt),
            RateCardSnapshot::timestamp($this->validUntil),
            $this->snapshotSha256,
            $this->canonicalSnapshotJson,
        ]);
    }
}
