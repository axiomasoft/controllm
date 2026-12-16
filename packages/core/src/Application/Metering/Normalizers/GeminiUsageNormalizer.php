<?php

declare(strict_types=1);

namespace ControLlm\Application\Metering\Normalizers;

use ControLlm\Contracts\Metering\UsageNormalizer;
use ControLlm\Domain\Dto\Metering\AttemptBinding;
use ControLlm\Domain\Dto\Metering\ModelSpec;
use ControLlm\Domain\Dto\Metering\NormalizedUsage;
use ControLlm\Domain\Dto\Metering\UsageReceipt;
use InvalidArgumentException;
use Override;
use Packman\Attributes\Api;

/**
 * Normalizes Google Gemini / Vertex AI `usageMetadata` payloads into canonical disjoint counters.
 */
#[Api(since: '1.3')]
final readonly class GeminiUsageNormalizer implements UsageNormalizer
{
    #[Override]
    public function supports(string $provider): bool
    {
        return in_array($provider, ['gemini', 'google', 'vertex_ai'], true);
    }

    #[Override]
    public function normalizeReceipt(array|string $rawPayload, ModelSpec $spec, AttemptBinding $binding): UsageReceipt
    {
        return UsageNormalizerRegistry::fromCounters($this, $rawPayload, $spec, $binding);
    }

    #[Override]
    public function normalize(string $model, array $rawPayload, bool $confirmed = true): NormalizedUsage
    {
        PayloadCounterReader::requireAny($rawPayload, 'promptTokenCount');
        PayloadCounterReader::requireAny($rawPayload, 'candidatesTokenCount');

        $prompt = PayloadCounterReader::counter($rawPayload, 'promptTokenCount');
        $cached = PayloadCounterReader::counter($rawPayload, 'cachedContentTokenCount');
        $candidates = PayloadCounterReader::counter($rawPayload, 'candidatesTokenCount');
        $thoughts = PayloadCounterReader::counter($rawPayload, 'thoughtsTokenCount');

        if ($cached > $prompt) {
            throw new InvalidArgumentException('Cached tokens exceed prompt tokens.');
        }

        return new NormalizedUsage(
            provider: 'gemini',
            model: $model,
            uncachedInputTokens: $prompt - $cached,
            cachedInputTokens: $cached,
            outputTokens: $candidates,
            reasoningTokens: $thoughts,
            usageConfirmed: $confirmed,
        );
    }
}
