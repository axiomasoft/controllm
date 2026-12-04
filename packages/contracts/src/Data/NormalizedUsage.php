<?php

declare(strict_types=1);

namespace ControLLM\Contracts\Data;

final readonly class NormalizedUsage
{
    public function __construct(
        public string $provider,
        public string $model,
        public int $textInputTokens = 0,
        public int $textOutputTokens = 0,
        public int $cachedInputTokens = 0,
        public int $reasoningTokens = 0,
        public int $cacheWriteTokens = 0,
        public int $audioInputMs = 0,
        public int $audioOutputMs = 0,
        public int $imageInputUnits = 0,
        public int $imageOutputUnits = 0,
        public int $documentPages = 0,
        public int $embeddingTokens = 0,
        public int $requestCount = 1,
        public bool $usageConfirmed = true,
    ) {}
}
