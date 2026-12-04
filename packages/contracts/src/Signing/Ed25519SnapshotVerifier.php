<?php

declare(strict_types=1);

namespace ControLLM\Contracts\Signing;

use ControLLM\Contracts\Data\ModelSpec;
use ControLLM\Contracts\Data\RateCardEntry;
use ControLLM\Contracts\Data\RateCardSnapshot;
use ControLLM\Contracts\Data\SignedRateCardSnapshot;
use ControLLM\Contracts\Exceptions\InvalidRateCardSignatureException;
use DateTimeImmutable;
use JsonException;

final readonly class Ed25519SnapshotVerifier
{
    /**
     * @param array<string, array<string, string>> $trustedKeys Map of issuerId => [keyId => base64PublicKey]
     */
    public function __construct(
        private array $trustedKeys = [],
    ) {}

    public function verify(
        SignedRateCardSnapshot $snapshot,
        ModelSpec $model,
        string $currency,
        int $creditScale,
        DateTimeImmutable $now,
    ): RateCardSnapshot {
        $publicKeyB64 = $this->trustedKeys[$snapshot->issuerId][$snapshot->issuerKeyId] ?? null;
        if (!is_string($publicKeyB64) || $publicKeyB64 === '') {
            throw new InvalidRateCardSignatureException('Untrusted rate card issuer or key id.');
        }

        if ($snapshot->validUntil <= $now) {
            throw new InvalidRateCardSignatureException('Signed rate card snapshot has expired.');
        }

        $computedSha256 = hash('sha256', $snapshot->canonicalSnapshotJson);
        if (!hash_equals($snapshot->snapshotSha256, $computedSha256)) {
            throw new InvalidRateCardSignatureException('Rate card snapshot SHA-256 mismatch.');
        }

        $sig = base64_decode($snapshot->signatureBase64, true);
        $pk = base64_decode($publicKeyB64, true);
        if (
            !is_string($sig)
            || !is_string($pk)
            || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES
            || strlen($pk) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
            || !sodium_crypto_sign_verify_detached($sig, $snapshot->canonicalSnapshotJson, $pk)
        ) {
            throw new InvalidRateCardSignatureException('Ed25519 signature verification failed.');
        }

        try {
            /** @var array<string, mixed> $decoded */
            $decoded = json_decode($snapshot->canonicalSnapshotJson, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidRateCardSignatureException('Invalid canonical rate card JSON.', 0, $e);
        }

        $entries = [];
        foreach ((array) ($decoded['entries'] ?? []) as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $entries[] = new RateCardEntry(
                provider: (string) ($raw['provider'] ?? ''),
                model: (string) ($raw['model'] ?? ''),
                providerCurrency: (string) ($raw['provider_currency'] ?? 'USD'),
                textInputMicrosPerMillion: $raw['text_input_micros_per_million'] ?? 0,
                textOutputMicrosPerMillion: $raw['text_output_micros_per_million'] ?? 0,
                cachedInputMicrosPerMillion: $raw['cached_input_micros_per_million'] ?? 0,
                reasoningMicrosPerMillion: $raw['reasoning_micros_per_million'] ?? 0,
                cacheWriteMicrosPerMillion: $raw['cache_write_micros_per_million'] ?? 0,
                audioInputMicrosPerMinute: $raw['audio_input_micros_per_minute'] ?? 0,
                audioOutputMicrosPerMinute: $raw['audio_output_micros_per_minute'] ?? 0,
                imageInputMicrosPerUnit: $raw['image_input_micros_per_unit'] ?? 0,
                imageOutputMicrosPerUnit: $raw['image_output_micros_per_unit'] ?? 0,
                documentPageMicrosPerUnit: $raw['document_page_micros_per_unit'] ?? 0,
                embeddingMicrosPerMillion: $raw['embedding_micros_per_million'] ?? 0,
                perRequestSurchargeMicros: $raw['per_request_surcharge_micros'] ?? 0,
            );
        }

        $card = new RateCardSnapshot(
            cardId: (string) ($decoded['card_id'] ?? $snapshot->snapshotSha256),
            issuer: $snapshot->issuerId,
            keyId: $snapshot->issuerKeyId,
            validFrom: new DateTimeImmutable((string) ($decoded['valid_from'] ?? $snapshot->issuedAt->format(DATE_ATOM))),
            validUntil: $snapshot->validUntil,
            entries: $entries,
            signature: $snapshot->signatureBase64,
            snapshotSha256: $snapshot->snapshotSha256,
        );

        $entry = $card->entryFor($model->provider, $model->model);
        if ($entry === null || $entry->providerCurrency !== $currency) {
            throw new InvalidRateCardSignatureException('Rate card does not cover requested model or currency.');
        }

        return $card;
    }
}
