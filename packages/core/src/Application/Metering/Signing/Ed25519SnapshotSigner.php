<?php

declare(strict_types=1);

namespace ControLlm\Application\Metering\Signing;

use ControLlm\Contracts\Metering\SnapshotSigner;
use ControLlm\Domain\Dto\Metering\RateCardSnapshot;
use ControLlm\Domain\Dto\Metering\SignedRateCardSnapshot;
use DateTimeImmutable;
use InvalidArgumentException;
use Override;
use Packman\Attributes\Api;
use SensitiveParameter;

/**
 * Ed25519 detached signer for immutable {@see RateCardSnapshot} payloads.
 */
#[Api(since: '1.3')]
final readonly class Ed25519SnapshotSigner implements SnapshotSigner
{
    #[Override]
    public function sign(
        RateCardSnapshot $snapshot,
        string $issuerId,
        string $issuerKeyId,
        #[SensitiveParameter] string $secretKeyBase64,
        DateTimeImmutable $issuedAt,
    ): SignedRateCardSnapshot {
        if (! RateCardSnapshot::isSigningIdentifier($issuerId)
            || ! RateCardSnapshot::isSigningIdentifier($issuerKeyId)
            || $snapshot->issuer !== $issuerId
            || $snapshot->keyId !== $issuerKeyId) {
            throw new InvalidArgumentException('Snapshot issuer and key must match the signing credentials.');
        }

        $secretKey = base64_decode($secretKeyBase64, true);
        if ($secretKey === false || strlen($secretKey) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new InvalidArgumentException('Invalid Ed25519 secret key.');
        }

        try {
            $json = $snapshot->json(includeSignature: false);
            $sha256 = hash('sha256', $json);
            $unsigned = new SignedRateCardSnapshot(
                issuerId: $issuerId,
                issuerKeyId: $issuerKeyId,
                issuedAt: $issuedAt,
                validUntil: $snapshot->validUntil,
                snapshotSha256: $sha256,
                canonicalSnapshotJson: $json,
                signatureBase64: '',
            );
            $signature = base64_encode(sodium_crypto_sign_detached($unsigned->signingTranscript(), $secretKey));

            return new SignedRateCardSnapshot(
                issuerId: $issuerId,
                issuerKeyId: $issuerKeyId,
                issuedAt: $issuedAt,
                validUntil: $snapshot->validUntil,
                snapshotSha256: $sha256,
                canonicalSnapshotJson: $json,
                signatureBase64: $signature,
            );
        } finally {
            sodium_memzero($secretKey);
        }
    }
}
