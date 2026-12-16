<?php

declare(strict_types=1);

namespace ControLlm\Domain\Dto\Metering;

use ControLlm\Application\Metering\MeteringMath;
use InvalidArgumentException;
use Packman\Attributes\Api;

/**
 * Complete per-modality rate table for explicit-weight credit conversion or provider rate-card valuation.
 */
#[Api(since: '1.3')]
final readonly class ExplicitModelWeights
{
    /** @var array<string, string> */
    private const array FIELDS = [
        'input_per_million_minor' => 'inputPerMillionMinor',
        'cached_input_per_million_minor' => 'cachedInputPerMillionMinor',
        'cache_write_per_million_minor' => 'cacheWritePerMillionMinor',
        'output_per_million_minor' => 'outputPerMillionMinor',
        'reasoning_per_million_minor' => 'reasoningPerMillionMinor',
        'embedding_per_million_minor' => 'embeddingPerMillionMinor',
        'audio_input_per_minute_minor' => 'audioInputPerMinuteMinor',
        'audio_output_per_minute_minor' => 'audioOutputPerMinuteMinor',
        'per_image_minor' => 'perImageMinor',
        'per_ocr_page_minor' => 'perOcrPageMinor',
        'storage_per_token_hour_minor' => 'storagePerTokenHourMinor',
        'fixed_call_minor' => 'fixedCallMinor',
        'cache_create_minor' => 'cacheCreateMinor',
    ];

    public function __construct(
        public int $inputPerMillionMinor,
        public int $cachedInputPerMillionMinor,
        public int $cacheWritePerMillionMinor,
        public int $outputPerMillionMinor,
        public int $reasoningPerMillionMinor,
        public int $embeddingPerMillionMinor,
        public int $audioInputPerMinuteMinor,
        public int $audioOutputPerMinuteMinor,
        public int $perImageMinor,
        public int $perOcrPageMinor,
        public int $storagePerTokenHourMinor,
        public int $fixedCallMinor,
        public int $cacheCreateMinor,
    ) {
        foreach (self::FIELDS as $field => $property) {
            $value = $this->{$property};
            MeteringMath::nonNegativeCounter($value, $field);
        }
    }

    /** @param array<array-key, mixed> $fields */
    public static function fromArray(array $fields): self
    {
        if (count($fields) !== count(self::FIELDS)) {
            throw new InvalidArgumentException('Explicit weights must cover every billable rate.');
        }

        return new self(
            inputPerMillionMinor: self::readInt($fields, 'input_per_million_minor'),
            cachedInputPerMillionMinor: self::readInt($fields, 'cached_input_per_million_minor'),
            cacheWritePerMillionMinor: self::readInt($fields, 'cache_write_per_million_minor'),
            outputPerMillionMinor: self::readInt($fields, 'output_per_million_minor'),
            reasoningPerMillionMinor: self::readInt($fields, 'reasoning_per_million_minor'),
            embeddingPerMillionMinor: self::readInt($fields, 'embedding_per_million_minor'),
            audioInputPerMinuteMinor: self::readInt($fields, 'audio_input_per_minute_minor'),
            audioOutputPerMinuteMinor: self::readInt($fields, 'audio_output_per_minute_minor'),
            perImageMinor: self::readInt($fields, 'per_image_minor'),
            perOcrPageMinor: self::readInt($fields, 'per_ocr_page_minor'),
            storagePerTokenHourMinor: self::readInt($fields, 'storage_per_token_hour_minor'),
            fixedCallMinor: self::readInt($fields, 'fixed_call_minor'),
            cacheCreateMinor: self::readInt($fields, 'cache_create_minor'),
        );
    }

    /** @return array<string, int> */
    public function toArray(): array
    {
        return [
            'input_per_million_minor' => $this->inputPerMillionMinor,
            'cached_input_per_million_minor' => $this->cachedInputPerMillionMinor,
            'cache_write_per_million_minor' => $this->cacheWritePerMillionMinor,
            'output_per_million_minor' => $this->outputPerMillionMinor,
            'reasoning_per_million_minor' => $this->reasoningPerMillionMinor,
            'embedding_per_million_minor' => $this->embeddingPerMillionMinor,
            'audio_input_per_minute_minor' => $this->audioInputPerMinuteMinor,
            'audio_output_per_minute_minor' => $this->audioOutputPerMinuteMinor,
            'per_image_minor' => $this->perImageMinor,
            'per_ocr_page_minor' => $this->perOcrPageMinor,
            'storage_per_token_hour_minor' => $this->storagePerTokenHourMinor,
            'fixed_call_minor' => $this->fixedCallMinor,
            'cache_create_minor' => $this->cacheCreateMinor,
        ];
    }

    /** @param array<array-key, mixed> $fields */
    private static function readInt(array $fields, string $key): int
    {
        if (! is_int($fields[$key] ?? null)) {
            throw new InvalidArgumentException('Invalid explicit weight: '.$key);
        }

        return $fields[$key];
    }
}
