<?php

declare(strict_types=1);

namespace ControLLM\Contracts\Data;

final readonly class RateCardEntry
{
    public function __construct(
        public string $provider,
        public string $model,
        public string $providerCurrency = 'USD',
        public int|string $textInputMicrosPerMillion = 0,
        public int|string $textOutputMicrosPerMillion = 0,
        public int|string $cachedInputMicrosPerMillion = 0,
        public int|string $reasoningMicrosPerMillion = 0,
        public int|string $cacheWriteMicrosPerMillion = 0,
        public int|string $audioInputMicrosPerMinute = 0,
        public int|string $audioOutputMicrosPerMinute = 0,
        public int|string $imageInputMicrosPerUnit = 0,
        public int|string $imageOutputMicrosPerUnit = 0,
        public int|string $documentPageMicrosPerUnit = 0,
        public int|string $embeddingMicrosPerMillion = 0,
        public int|string $perRequestSurchargeMicros = 0,
    ) {}

    /**
     * @return array<string, int|string>
     */
    public function toArray(): array
    {
        return [
            'provider' => $this->provider,
            'model' => $this->model,
            'provider_currency' => $this->providerCurrency,
            'text_input_micros_per_million' => $this->textInputMicrosPerMillion,
            'text_output_micros_per_million' => $this->textOutputMicrosPerMillion,
            'cached_input_micros_per_million' => $this->cachedInputMicrosPerMillion,
            'reasoning_micros_per_million' => $this->reasoningMicrosPerMillion,
            'cache_write_micros_per_million' => $this->cacheWriteMicrosPerMillion,
            'audio_input_micros_per_minute' => $this->audioInputMicrosPerMinute,
            'audio_output_micros_per_minute' => $this->audioOutputMicrosPerMinute,
            'image_input_micros_per_unit' => $this->imageInputMicrosPerUnit,
            'image_output_micros_per_unit' => $this->imageOutputMicrosPerUnit,
            'document_page_micros_per_unit' => $this->documentPageMicrosPerUnit,
            'embedding_micros_per_million' => $this->embeddingMicrosPerMillion,
            'per_request_surcharge_micros' => $this->perRequestSurchargeMicros,
        ];
    }
}
