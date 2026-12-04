<?php

declare(strict_types=1);

namespace ControLLM\Contracts\Data;

final readonly class ModelCapabilities
{
    public function __construct(
        public int $maxContextTokens,
        public int $maxOutputTokens,
        public bool $supportsMaxOutputTokens = true,
        public bool $supportsReasoning = false,
        public int $maxReasoningTokens = 0,
        public bool $jointOutputAndReasoningCap = false,
        public bool $supportsAudio = false,
    ) {}
}
