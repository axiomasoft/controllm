<?php

declare(strict_types=1);

namespace ControLlm\Domain\Dto\Metering;

use ControLlm\Application\Metering\MeteringMath;
use ControLlm\Application\Schema\CanonicalJson;
use InvalidArgumentException;
use Packman\Attributes\Api;
use stdClass;

/**
 * Canonical disjoint multi-modality usage counters with deterministic SHA-256 digest.
 */
#[Api(since: '1.3')]
final readonly class NormalizedUsage
{
    public const int SCHEMA_VERSION = 1;

    /** @var array<string, string> */
    private const array COUNTERS = [
        'uncached_input_tokens' => 'uncachedInputTokens',
        'cached_input_tokens' => 'cachedInputTokens',
        'cache_write_tokens' => 'cacheWriteTokens',
        'output_tokens' => 'outputTokens',
        'reasoning_tokens' => 'reasoningTokens',
        'audio_input_ms' => 'audioInputMs',
        'audio_output_ms' => 'audioOutputMs',
        'image_units' => 'imageUnits',
        'embedding_tokens' => 'embeddingTokens',
        'ocr_pages' => 'ocrPages',
        'cache_storage_token_hours' => 'cacheStorageTokenHours',
    ];

    public string $usageDigest;

    /**
     * @param  bool|array<string, int>  $unknown
     */
    public function __construct(
        public string $provider = 'unknown',
        public string $model = 'unknown',
        public int $uncachedInputTokens = 0,
        public int $cachedInputTokens = 0,
        public int $cacheWriteTokens = 0,
        public int $outputTokens = 0,
        public int $reasoningTokens = 0,
        public int $audioInputMs = 0,
        public int $audioOutputMs = 0,
        public int $imageUnits = 0,
        public int $embeddingTokens = 0,
        public int $ocrPages = 0,
        public int $cacheStorageTokenHours = 0,
        public bool|array $unknown = false,
        public bool $usageConfirmed = true,
        ?string $usageDigest = null,
        public ?AttributionContext $attribution = null,
    ) {
        foreach (self::COUNTERS as $field => $property) {
            $value = $this->{$property};
            MeteringMath::nonNegativeCounter($value, $field);
        }
        foreach (is_array($unknown) ? $unknown : [] as $key => $count) {
            MeteringMath::nonNegativeCounter($count, "unknown.{$key}");
        }
        if ($attribution !== null && in_array('', $attribution->dimensions, true)) {
            throw new InvalidArgumentException('Normalized usage attribution values must be non-empty.');
        }
        if ($usageDigest !== null && preg_match('/^[a-f0-9]{64}$/D', $usageDigest) !== 1) {
            throw new InvalidArgumentException('Invalid normalized usage digest.');
        }
        $this->usageDigest = $usageDigest ?? CanonicalJson::hash($this->payload());
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return $this->payload() + ['usage_digest' => $this->usageDigest];
    }

    /** @param array<array-key, mixed> $fields */
    public static function fromArray(array $fields): self
    {
        $required = array_keys(self::COUNTERS);
        $required[] = 'schema_version';
        $required[] = 'unknown';
        $required[] = 'usage_confirmed';
        $required[] = 'usage_digest';

        if (array_diff($required, array_keys($fields)) !== []
            || array_diff(array_keys($fields), [...$required, 'attribution']) !== []
            || $fields['schema_version'] !== self::SCHEMA_VERSION
            || ! is_bool($fields['unknown'])
            || ! is_bool($fields['usage_confirmed'])
            || ! is_string($fields['usage_digest'])) {
            throw new InvalidArgumentException('Invalid normalized usage fields.');
        }

        $attribution = null;
        if (array_key_exists('attribution', $fields)) {
            $dimensions = $fields['attribution'];
            if ($dimensions instanceof stdClass) {
                $dimensions = get_object_vars($dimensions);
            }
            if (! is_array($dimensions)) {
                throw new InvalidArgumentException('Expected attribution object.');
            }
            $attribution = new AttributionContext(dimensions: $dimensions);
        }

        return new self(
            uncachedInputTokens: self::readCounter($fields, 'uncached_input_tokens'),
            cachedInputTokens: self::readCounter($fields, 'cached_input_tokens'),
            cacheWriteTokens: self::readCounter($fields, 'cache_write_tokens'),
            outputTokens: self::readCounter($fields, 'output_tokens'),
            reasoningTokens: self::readCounter($fields, 'reasoning_tokens'),
            audioInputMs: self::readCounter($fields, 'audio_input_ms'),
            audioOutputMs: self::readCounter($fields, 'audio_output_ms'),
            imageUnits: self::readCounter($fields, 'image_units'),
            embeddingTokens: self::readCounter($fields, 'embedding_tokens'),
            ocrPages: self::readCounter($fields, 'ocr_pages'),
            cacheStorageTokenHours: self::readCounter($fields, 'cache_storage_token_hours'),
            unknown: $fields['unknown'],
            usageConfirmed: $fields['usage_confirmed'],
            usageDigest: $fields['usage_digest'],
            attribution: $attribution,
        );
    }

    public function json(): string
    {
        return CanonicalJson::encode($this->toArray());
    }

    public static function restore(string $json): self
    {
        $fields = CanonicalJson::decodeAssocObject($json);
        if (array_key_exists('attribution', $fields)) {
            $object = CanonicalJson::decodeObject($json);
            if (! property_exists($object, 'attribution') || ! $object->attribution instanceof stdClass) {
                throw new InvalidArgumentException('Expected attribution object.');
            }
            $fields['attribution'] = $object->attribution;
        }

        return self::fromArray($fields);
    }

    public function hasUnknownCounters(): bool
    {
        return (bool) $this->unknown;
    }

    /** @return array<string, mixed> */
    private function payload(): array
    {
        $fields = [
            'schema_version' => self::SCHEMA_VERSION,
            'uncached_input_tokens' => $this->uncachedInputTokens,
            'cached_input_tokens' => $this->cachedInputTokens,
            'cache_write_tokens' => $this->cacheWriteTokens,
            'output_tokens' => $this->outputTokens,
            'reasoning_tokens' => $this->reasoningTokens,
            'audio_input_ms' => $this->audioInputMs,
            'audio_output_ms' => $this->audioOutputMs,
            'image_units' => $this->imageUnits,
            'embedding_tokens' => $this->embeddingTokens,
            'ocr_pages' => $this->ocrPages,
            'cache_storage_token_hours' => $this->cacheStorageTokenHours,
            'unknown' => $this->hasUnknownCounters(),
            'usage_confirmed' => $this->usageConfirmed,
        ];

        if ($this->attribution !== null) {
            $fields['attribution'] = (object) $this->attribution->dimensions;
        }

        return $fields;
    }

    /** @param array<array-key, mixed> $fields */
    private static function readCounter(array $fields, string $key): int
    {
        if (! is_int($fields[$key] ?? null)) {
            throw new InvalidArgumentException('Invalid normalized usage counter: '.$key);
        }

        return $fields[$key];
    }
}
