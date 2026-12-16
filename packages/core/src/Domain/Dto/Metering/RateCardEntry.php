<?php

declare(strict_types=1);

namespace ControLlm\Domain\Dto\Metering;

use ControLlm\Application\Metering\MeteringMath;
use ControLlm\Domain\Enums\BillingMode;
use InvalidArgumentException;
use Packman\Attributes\Api;

/**
 * Immutable provider rate-card entry denominated in ISO-4217 currency micros (10^-6).
 */
#[Api(since: '1.3')]
final readonly class RateCardEntry
{
    /** @var array<string, string> */
    private const array SNAPSHOT_RATES = [
        'input_per_million_micros' => 'textInputMicrosPerMillion',
        'cached_input_per_million_micros' => 'cachedInputMicrosPerMillion',
        'cache_write_per_million_micros' => 'cacheWriteMicrosPerMillion',
        'output_per_million_micros' => 'textOutputMicrosPerMillion',
        'reasoning_per_million_micros' => 'reasoningMicrosPerMillion',
        'embedding_per_million_micros' => 'embeddingMicrosPerMillion',
        'audio_input_per_minute_micros' => 'audioInputMicrosPerMinute',
        'audio_output_per_minute_micros' => 'audioOutputMicrosPerMinute',
        'per_image_micros' => 'imageInputMicrosPerUnit',
        'per_ocr_page_micros' => 'documentPageMicrosPerUnit',
        'storage_per_token_hour_micros' => 'storagePerTokenHourMicros',
        'fixed_call_micros' => 'perRequestSurchargeMicros',
        'cache_create_micros' => 'cacheCreateMicros',
    ];

    public function __construct(
        public string $provider,
        public string $model,
        public string $providerCurrency = 'USD',
        public int $textInputMicrosPerMillion = 0,
        public int $textOutputMicrosPerMillion = 0,
        public int $cachedInputMicrosPerMillion = 0,
        public int $reasoningMicrosPerMillion = 0,
        public int $cacheWriteMicrosPerMillion = 0,
        public int $audioInputMicrosPerMinute = 0,
        public int $audioOutputMicrosPerMinute = 0,
        public int $imageInputMicrosPerUnit = 0,
        public int $imageOutputMicrosPerUnit = 0,
        public int $documentPageMicrosPerUnit = 0,
        public int $embeddingMicrosPerMillion = 0,
        public int $perRequestSurchargeMicros = 0,
        public BillingMode $billingMode = BillingMode::MeteredApi,
        public bool $thinkingIncludedInOutput = false,
        public bool $supportsMaxOutputTokens = true,
        public bool $supportsMaxReasoningTokens = false,
        public int $storagePerTokenHourMicros = 0,
        public int $cacheCreateMicros = 0,
        public bool $cachedInputRateSpecified = true,
        public bool $cacheWriteRateSpecified = true,
    ) {
        if (! ModelSpec::validIdentifier($provider, 64) || ! ModelSpec::validIdentifier($model, 128)) {
            throw new InvalidArgumentException('RateCardEntry requires non-empty provider and model.');
        }
        if (preg_match('/^[A-Z]{3}$/D', $this->providerCurrency) !== 1) {
            throw new InvalidArgumentException("Invalid providerCurrency '{$this->providerCurrency}'.");
        }
        foreach ([
            $textInputMicrosPerMillion,
            $textOutputMicrosPerMillion,
            $cachedInputMicrosPerMillion,
            $reasoningMicrosPerMillion,
            $cacheWriteMicrosPerMillion,
            $audioInputMicrosPerMinute,
            $audioOutputMicrosPerMinute,
            $imageInputMicrosPerUnit,
            $imageOutputMicrosPerUnit,
            $documentPageMicrosPerUnit,
            $embeddingMicrosPerMillion,
            $perRequestSurchargeMicros,
            $storagePerTokenHourMicros,
            $cacheCreateMicros,
        ] as $rate) {
            MeteringMath::nonNegativeCounter($rate, 'rate');
        }
    }

    public function modelKey(): string
    {
        return $this->provider.':'.$this->model;
    }

    /** @return array<string, int|string|bool|null> */
    public function toSnapshotArray(): array
    {
        return [
            'provider' => $this->provider,
            'model' => $this->model,
            'billing_mode' => $this->billingMode->value,
            'thinking_included_in_output' => $this->thinkingIncludedInOutput,
            'supports_max_output_tokens' => $this->supportsMaxOutputTokens,
            'supports_max_reasoning_tokens' => $this->supportsMaxReasoningTokens,
            'input_per_million_micros' => $this->textInputMicrosPerMillion,
            'cached_input_per_million_micros' => $this->cachedInputRateSpecified ? $this->cachedInputMicrosPerMillion : null,
            'cache_write_per_million_micros' => $this->cacheWriteRateSpecified ? $this->cacheWriteMicrosPerMillion : null,
            'output_per_million_micros' => $this->textOutputMicrosPerMillion,
            'reasoning_per_million_micros' => $this->reasoningMicrosPerMillion,
            'embedding_per_million_micros' => $this->embeddingMicrosPerMillion,
            'audio_input_per_minute_micros' => $this->audioInputMicrosPerMinute,
            'audio_output_per_minute_micros' => $this->audioOutputMicrosPerMinute,
            'per_image_micros' => $this->imageInputMicrosPerUnit,
            'per_ocr_page_micros' => $this->documentPageMicrosPerUnit,
            'storage_per_token_hour_micros' => $this->storagePerTokenHourMicros,
            'fixed_call_micros' => $this->perRequestSurchargeMicros,
            'cache_create_micros' => $this->cacheCreateMicros,
        ];
    }

    /** @param array<array-key, mixed> $fields */
    public static function fromSnapshotArray(array $fields, string $currency): self
    {
        $flags = ['thinking_included_in_output', 'supports_max_output_tokens', 'supports_max_reasoning_tokens'];
        if (array_diff(array_keys($fields), [...array_keys(self::SNAPSHOT_RATES), ...$flags, 'provider', 'model', 'billing_mode']) !== []
            || ! is_string($fields['provider'] ?? null)
            || ! is_string($fields['model'] ?? null)
            || ! is_string($fields['billing_mode'] ?? null)
            || ($mode = BillingMode::tryFrom($fields['billing_mode'])) === null) {
            throw new InvalidArgumentException('Invalid rate card entry.');
        }

        foreach ($flags as $flag) {
            if (! is_bool($fields[$flag] ?? null)) {
                throw new InvalidArgumentException('Invalid rate card capability: '.$flag);
            }
        }

        $cachedRaw = $fields['cached_input_per_million_micros'] ?? null;
        $cacheWriteRaw = $fields['cache_write_per_million_micros'] ?? null;

        return new self(
            provider: $fields['provider'],
            model: $fields['model'],
            providerCurrency: $currency,
            textInputMicrosPerMillion: self::readRate($fields, 'input_per_million_micros'),
            textOutputMicrosPerMillion: self::readRate($fields, 'output_per_million_micros'),
            cachedInputMicrosPerMillion: $cachedRaw === null ? 0 : self::readRate($fields, 'cached_input_per_million_micros'),
            reasoningMicrosPerMillion: self::readRate($fields, 'reasoning_per_million_micros'),
            cacheWriteMicrosPerMillion: $cacheWriteRaw === null ? 0 : self::readRate($fields, 'cache_write_per_million_micros'),
            audioInputMicrosPerMinute: self::readRate($fields, 'audio_input_per_minute_micros'),
            audioOutputMicrosPerMinute: self::readRate($fields, 'audio_output_per_minute_micros'),
            imageInputMicrosPerUnit: self::readRate($fields, 'per_image_micros'),
            documentPageMicrosPerUnit: self::readRate($fields, 'per_ocr_page_micros'),
            embeddingMicrosPerMillion: self::readRate($fields, 'embedding_per_million_micros'),
            perRequestSurchargeMicros: self::readRate($fields, 'fixed_call_micros'),
            billingMode: $mode,
            thinkingIncludedInOutput: self::readBool($fields, 'thinking_included_in_output'),
            supportsMaxOutputTokens: self::readBool($fields, 'supports_max_output_tokens'),
            supportsMaxReasoningTokens: self::readBool($fields, 'supports_max_reasoning_tokens'),
            storagePerTokenHourMicros: self::readRate($fields, 'storage_per_token_hour_micros'),
            cacheCreateMicros: self::readRate($fields, 'cache_create_micros'),
            cachedInputRateSpecified: $cachedRaw !== null,
            cacheWriteRateSpecified: $cacheWriteRaw !== null,
        );
    }

    /** @param array<array-key, mixed> $fields */
    private static function readBool(array $fields, string $key): bool
    {
        if (! is_bool($fields[$key] ?? null)) {
            throw new InvalidArgumentException('Invalid rate card capability: '.$key);
        }

        return $fields[$key];
    }

    /** @param array<array-key, mixed> $fields */
    private static function readRate(array $fields, string $key): int
    {
        if (! is_int($fields[$key] ?? null)) {
            throw new InvalidArgumentException('Invalid rate card rate: '.$key);
        }

        return $fields[$key];
    }
}
