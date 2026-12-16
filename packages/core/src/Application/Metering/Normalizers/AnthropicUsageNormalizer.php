<?php

declare(strict_types=1);

namespace ControLlm\Application\Metering\Normalizers;

use ControLlm\Contracts\Metering\UsageNormalizer;
use ControLlm\Domain\Dto\Metering\AttemptBinding;
use ControLlm\Domain\Dto\Metering\ModelSpec;
use ControLlm\Domain\Dto\Metering\NormalizedUsage;
use ControLlm\Domain\Dto\Metering\UsageReceipt;
use Override;
use Packman\Attributes\Api;

/**
 * Normalizes Anthropic Messages API usage payloads into canonical disjoint counters.
 */
#[Api(since: '1.3')]
final readonly class AnthropicUsageNormalizer implements UsageNormalizer
{
    #[Override]
    public function supports(string $provider): bool
    {
        return $provider === 'anthropic';
    }

    #[Override]
    public function normalizeReceipt(array|string $rawPayload, ModelSpec $spec, AttemptBinding $binding): UsageReceipt
    {
        return UsageNormalizerRegistry::fromCounters($this, $rawPayload, $spec, $binding);
    }

    #[Override]
    public function normalize(string $model, array $rawPayload, bool $confirmed = true): NormalizedUsage
    {
        PayloadCounterReader::requireAny($rawPayload, 'input_tokens');
        PayloadCounterReader::requireAny($rawPayload, 'output_tokens');

        return new NormalizedUsage(
            provider: 'anthropic',
            model: $model,
            uncachedInputTokens: PayloadCounterReader::counter($rawPayload, 'input_tokens'),
            cachedInputTokens: PayloadCounterReader::counter($rawPayload, 'cache_read_input_tokens'),
            cacheWriteTokens: PayloadCounterReader::counter($rawPayload, 'cache_creation_input_tokens'),
            outputTokens: PayloadCounterReader::counter($rawPayload, 'output_tokens'),
            reasoningTokens: PayloadCounterReader::counter($rawPayload, 'thinking_tokens'),
            usageConfirmed: $confirmed,
        );
    }
}
