<?php

declare(strict_types=1);

namespace ControLlm\Application\Metering\Signing;

use ControLlm\Contracts\Metering\SnapshotVerifier;
use ControLlm\Domain\Dto\Metering\ModelSpec;
use ControLlm\Domain\Dto\Metering\RateCardSnapshot;
use ControLlm\Domain\Dto\Metering\SignedRateCardSnapshot;
use ControLlm\Errors\InvalidRateCardSignatureException;
use DateMalformedStringException;
use DateTimeImmutable;
use InvalidArgumentException;
use JsonException;
use Override;
use Packman\Attributes\Api;

/**
 * Ed25519 signature, digest, model-spec, and validity-window verifier for signed rate card snapshots.
 */
#[Api(since: '1.3')]
final readonly class Ed25519SnapshotVerifier implements SnapshotVerifier
{
    /** @param array<string, array<string, string>> $trustedPublicKeys Map of issuerId => [keyId => base64PublicKey] */
    public function __construct(
        private array $trustedPublicKeys,
    ) {}

    #[Override]
    public function verify(
        SignedRateCardSnapshot $signed,
        ModelSpec $expectedSpec,
        string $expectedCurrency,
        int $expectedCreditScale,
        DateTimeImmutable $now,
    ): RateCardSnapshot {
        $encodedKey = $this->trustedPublicKeys[$signed->issuerId][$signed->issuerKeyId] ?? null;
        if ($encodedKey === null
            || ! RateCardSnapshot::isSigningIdentifier($signed->issuerId)
            || ! RateCardSnapshot::isSigningIdentifier($signed->issuerKeyId)) {
            throw new InvalidRateCardSignatureException('Unknown signing issuer or key.');
        }

        if (! hash_equals(hash('sha256', $signed->canonicalSnapshotJson), $signed->snapshotSha256)) {
            throw new InvalidRateCardSignatureException('Snapshot SHA-256 mismatch.');
        }

        $key = base64_decode($encodedKey, true);
        $signature = base64_decode($signed->signatureBase64, true);
        if ($key === false
            || strlen($key) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
            || $signature === false
            || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES
            || base64_encode($signature) !== $signed->signatureBase64
            || ! sodium_crypto_sign_verify_detached($signature, $signed->signingTranscript(), $key)) {
            throw new InvalidRateCardSignatureException('Invalid Ed25519 snapshot signature.');
        }

        try {
            $snapshot = RateCardSnapshot::restore($signed->canonicalSnapshotJson);
        } catch (InvalidArgumentException|JsonException|DateMalformedStringException $exception) {
            throw new InvalidRateCardSignatureException('Invalid signed snapshot payload.', previous: $exception);
        }

        if ($snapshot->json(includeSignature: false) !== $signed->canonicalSnapshotJson
            || $snapshot->issuer !== $signed->issuerId
            || $snapshot->keyId !== $signed->issuerKeyId
            || RateCardSnapshot::timestamp($snapshot->validUntil) !== RateCardSnapshot::timestamp($signed->validUntil)
            || $snapshot->validFrom > $now
            || $now >= $snapshot->validUntil
            || $signed->issuedAt > $now
            || $snapshot->entry->provider !== $expectedSpec->provider
            || $snapshot->entry->model !== $expectedSpec->model
            || $snapshot->entry->billingMode !== $expectedSpec->billingMode
            || $snapshot->entry->providerCurrency !== $expectedCurrency
            || $snapshot->creditPolicy->creditScale !== $expectedCreditScale) {
            throw new InvalidRateCardSignatureException('Signed snapshot does not match the requested model, policy or validity window.');
        }

        return $snapshot;
    }
}
