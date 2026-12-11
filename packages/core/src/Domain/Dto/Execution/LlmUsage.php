<?php

declare(strict_types=1);

namespace ControLlm\Domain\Dto\Execution;

use Packman\Attributes\Api;

/**
 * Учёт токенов одного вызова. `cachedTokens` — отдельное поле (не подмножество
 * `promptTokens`) — обязателен для расчёта `cost_micros` по кэш-тарифу и для метрик
 * экономии на implicit/explicit caching.
 */
#[Api(since: '1.0')]
final readonly class LlmUsage
{
    public function __construct(
        public int $promptTokens,
        public int $completionTokens,
        public int $cachedTokens,
        public int $totalTokens,
    ) {}
}
