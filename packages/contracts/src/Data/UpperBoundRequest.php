<?php

declare(strict_types=1);

namespace ControLLM\Contracts\Data;

final readonly class UpperBoundRequest
{
    public function __construct(
        public string $provider,
        public string $model,
        public int $promptTokens,
        public int $requestedMaxOutputTokens,
        public ?int $requestedMaxReasoningTokens = null,
        public ?int $requestedCombinedCap = null,
    ) {}
}
