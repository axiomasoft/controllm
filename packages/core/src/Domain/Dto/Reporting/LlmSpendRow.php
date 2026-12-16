<?php

declare(strict_types=1);

namespace ControLlm\Domain\Dto\Reporting;

use Packman\Attributes\Api;

/**
 * Одна строка отчёта расхода (`ai:cost-report`) — агрегат за окно по `(provider, model, purpose)`
 * + посчитанная экономия explicit-кэша (`LlmSpendReporter::report()`).
 */
#[Api(since: '1.0')]
final readonly class LlmSpendRow
{
    public function __construct(
        public string $provider,
        public string $model,
        public string $purpose,
        public int $calls,
        public int $promptTokens,
        public int $cachedTokens,
        public int $completionTokens,
        public int $costMicros,
        public ?int $savingsMicros,
        public int $unknownCalls = 0,
        public int $reservedMicros = 0,
        public int $thinkingTokens = 0,
        public int $cacheWrite30mTokens = 0,
        public int $cacheWrite12hTokens = 0,
        public ?string $billingMode = null,
    ) {}
}
