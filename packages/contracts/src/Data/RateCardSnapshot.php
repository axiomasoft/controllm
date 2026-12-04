<?php

declare(strict_types=1);

namespace ControLLM\Contracts\Data;

use ControLLM\Contracts\Support\CanonicalJson;
use DateTimeImmutable;
use DateTimeZone;

final readonly class RateCardSnapshot
{
    public string $snapshotSha256;

    /**
     * @param list<RateCardEntry> $entries
     */
    public function __construct(
        public string $cardId,
        public string $issuer,
        public string $keyId,
        public DateTimeImmutable $validFrom,
        public DateTimeImmutable $validUntil,
        public array $entries,
        public ?string $signature = null,
        ?string $snapshotSha256 = null,
    ) {
        $this->snapshotSha256 = $snapshotSha256 ?? hash('sha256', CanonicalJson::encode($this->unsignedPayload()));
    }

    public function entryFor(string $provider, string $model): ?RateCardEntry
    {
        foreach ($this->entries as $entry) {
            if ($entry->provider === $provider && $entry->model === $model) {
                return $entry;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    public function unsignedPayload(): array
    {
        $utc = new DateTimeZone('UTC');

        return [
            'card_id' => $this->cardId,
            'issuer' => $this->issuer,
            'valid_from' => $this->validFrom->setTimezone($utc)->format('Y-m-d\TH:i:s.uP'),
            'valid_until' => $this->validUntil->setTimezone($utc)->format('Y-m-d\TH:i:s.uP'),
            'entries' => array_map(static fn (RateCardEntry $entry): array => $entry->toArray(), $this->entries),
        ];
    }

    public function withSignature(string $signatureBase64): self
    {
        return new self(
            cardId: $this->cardId,
            issuer: $this->issuer,
            keyId: $this->keyId,
            validFrom: $this->validFrom,
            validUntil: $this->validUntil,
            entries: $this->entries,
            signature: $signatureBase64,
            snapshotSha256: $this->snapshotSha256,
        );
    }
}
