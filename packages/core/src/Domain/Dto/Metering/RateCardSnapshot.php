<?php

declare(strict_types=1);

namespace ControLlm\Domain\Dto\Metering;

use ControLlm\Application\Schema\CanonicalJson;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Packman\Attributes\Api;
use stdClass;

/**
 * Signed immutable pricing and credit-policy snapshot pinned by SHA-256 and verified via Ed25519 transcript.
 */
#[Api(since: '1.3')]
final readonly class RateCardSnapshot
{
    public string $snapshotSha256;

    public string $rateCardDigest;

    public string $creditPolicyDigest;

    public function __construct(
        public string $cardId,
        public string $issuer,
        public string $keyId,
        public DateTimeImmutable $validFrom,
        public DateTimeImmutable $validUntil,
        public RateCardEntry $entry,
        public CreditPolicy $creditPolicy,
        public string $signatureAlgorithm = 'ed25519',
        public string $signature = '',
        public int $schemaVersion = 1,
        ?string $snapshotSha256 = null,
        public int $version = 1,
        public string $boundEvidence = 'rate_card',
        public ?AttributionContext $attribution = null,
    ) {
        if ($this->validUntil <= $this->validFrom) {
            throw new InvalidArgumentException('RateCardSnapshot validUntil must be strictly greater than validFrom.');
        }
        if ($schemaVersion !== 1
            || $signatureAlgorithm !== 'ed25519'
            || $version < 1
            || ! ModelSpec::validIdentifier($cardId, 120)
            || ! self::isSigningIdentifier($issuer)
            || ! self::isSigningIdentifier($keyId)
            || ! ModelSpec::validIdentifier($boundEvidence, 255)
            || ($signature !== '' && ! self::isSignature($signature))) {
            throw new InvalidArgumentException('Invalid rate card snapshot.');
        }

        $this->rateCardDigest = CanonicalJson::hash($this->rateCardFields());
        $this->creditPolicyDigest = CanonicalJson::hash($creditPolicy->toArray());

        $computed = hash('sha256', $this->json(includeSignature: false));
        if ($snapshotSha256 !== null && ! hash_equals($computed, $snapshotSha256)) {
            throw new InvalidArgumentException('Snapshot SHA-256 mismatch.');
        }
        $this->snapshotSha256 = $snapshotSha256 ?? $computed;
    }

    public static function isSigningIdentifier(string $value): bool
    {
        return ModelSpec::validIdentifier($value, 120) && ! str_contains($value, "\n") && ! str_contains($value, "\r");
    }

    public static function timestamp(DateTimeImmutable $timestamp): string
    {
        return $timestamp->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $fields = $this->rateCardFields() + [
            'rate_card_digest' => $this->rateCardDigest,
            'credit_policy_digest' => $this->creditPolicyDigest,
            'credit_policy' => $this->creditPolicy->toArray(),
        ];
        if ($this->signature !== '') {
            $fields['signature'] = $this->signature;
        }

        return $fields;
    }

    public function json(bool $includeSignature = true): string
    {
        $fields = $this->toArray();
        if (! $includeSignature) {
            unset($fields['signature']);
        }

        return CanonicalJson::encode($fields);
    }

    public static function restore(string $json): self
    {
        $fields = CanonicalJson::decodeAssocObject($json);
        $object = CanonicalJson::decodeObject($json);
        if (property_exists($object, 'attribution')) {
            if (! $object->attribution instanceof stdClass) {
                throw new InvalidArgumentException('Expected attribution object.');
            }
            $fields['attribution'] = $object->attribution;
        }

        return self::fromArray($fields);
    }

    /** @param array<string, mixed> $fields */
    public static function fromArray(array $fields): self
    {
        $textFields = [
            'slug',
            'issuer_id',
            'key_id',
            'currency',
            'valid_from',
            'valid_until',
            'bound_evidence',
            'rate_card_digest',
            'credit_policy_digest',
        ];
        if (($fields['schema_version'] ?? null) !== 1
            || ! is_int($fields['version'] ?? null)
            || ! is_array($fields['entry'] ?? null)
            || ! is_array($fields['credit_policy'] ?? null)
            || array_diff(array_keys($fields), [
                ...$textFields,
                'schema_version',
                'version',
                'entry',
                'credit_policy',
                'signature',
                'attribution',
            ]) !== []) {
            throw new InvalidArgumentException('Invalid rate card snapshot fields.');
        }

        $text = [];
        foreach ($textFields as $field) {
            $value = $fields[$field] ?? null;
            if (! is_string($value)) {
                throw new InvalidArgumentException('Invalid rate card snapshot field: '.$field);
            }
            $text[$field] = $value;
        }

        $signature = array_key_exists('signature', $fields) ? $fields['signature'] : '';
        if (! is_string($signature) || (array_key_exists('signature', $fields) && ! self::isSignature($signature))) {
            throw new InvalidArgumentException('Invalid detached signature.');
        }

        $attribution = null;
        if (array_key_exists('attribution', $fields)) {
            $dimensions = $fields['attribution'];
            if ($dimensions instanceof stdClass) {
                $dimensions = get_object_vars($dimensions);
            }
            if (! is_array($dimensions)) {
                throw new InvalidArgumentException('Invalid snapshot attribution.');
            }
            $attribution = new AttributionContext(dimensions: $dimensions);
        }

        $snapshot = new self(
            cardId: $text['slug'],
            issuer: $text['issuer_id'],
            keyId: $text['key_id'],
            validFrom: self::parseDate($text['valid_from']),
            validUntil: self::parseDate($text['valid_until']),
            entry: RateCardEntry::fromSnapshotArray($fields['entry'], $text['currency']),
            creditPolicy: CreditPolicy::fromArray($fields['credit_policy']),
            signature: $signature,
            version: $fields['version'],
            boundEvidence: $text['bound_evidence'],
            attribution: $attribution,
        );

        if ($snapshot->rateCardDigest !== $text['rate_card_digest']
            || $snapshot->creditPolicyDigest !== $text['credit_policy_digest']) {
            throw new InvalidArgumentException('Rate card or credit policy digest mismatch.');
        }

        return $snapshot;
    }

    private static function isSignature(string $value): bool
    {
        $bytes = base64_decode($value, true);

        return $bytes !== false && strlen($bytes) === SODIUM_CRYPTO_SIGN_BYTES && base64_encode($bytes) === $value;
    }

    /** @return array<string, mixed> */
    private function rateCardFields(): array
    {
        $fields = [
            'schema_version' => $this->schemaVersion,
            'slug' => $this->cardId,
            'version' => $this->version,
            'issuer_id' => $this->issuer,
            'key_id' => $this->keyId,
            'currency' => $this->entry->providerCurrency,
            'valid_from' => self::timestamp($this->validFrom),
            'valid_until' => self::timestamp($this->validUntil),
            'bound_evidence' => $this->boundEvidence,
            'entry' => $this->entry->toSnapshotArray(),
        ];
        if ($this->attribution !== null) {
            $fields['attribution'] = (object) $this->attribution->dimensions;
        }

        return $fields;
    }

    private static function parseDate(string $value): DateTimeImmutable
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})$/D', $value) !== 1) {
            throw new InvalidArgumentException('Invalid rate card timestamp.');
        }
        $date = new DateTimeImmutable($value);
        if (DateTimeImmutable::getLastErrors() !== false) {
            throw new InvalidArgumentException('Invalid rate card timestamp.');
        }

        return $date;
    }
}
