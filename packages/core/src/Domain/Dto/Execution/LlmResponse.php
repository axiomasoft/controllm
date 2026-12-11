<?php

declare(strict_types=1);

namespace ControLlm\Domain\Dto\Execution;

use Packman\Attributes\Api;
use ControLlm\Domain\Enums\FinishReason;

/**
 * Нетипизированный текстовый ответ провайдера. `raw` — сырой текст ответа.
 */
#[Api(since: '1.0')]
final readonly class LlmResponse
{
    public function __construct(
        public string $data,
        public LlmUsage $usage,
        public FinishReason $finishReason,
        public string $raw,
    ) {}
}
