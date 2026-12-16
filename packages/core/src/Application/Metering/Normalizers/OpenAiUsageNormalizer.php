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
 * Normalizes OpenAI / Azure OpenAI usage payloads into disjoint token and audio counters.
 */
#[Api(since: '1.3')]
final readonly class OpenAiUsageNormalizer implements UsageNormalizer
{
    #[Override]
    public function supports(string $provider): bool
    {
        return in_array($provider, ['openai', 'azure_openai'], true);
    }

    #[Override]
    public function normalizeReceipt(array|string $rawPayload, ModelSpec $spec, AttemptBinding $binding): UsageReceipt
    {
        return UsageNormalizerRegistry::fromCounters($this, $rawPayload, $spec, $binding);
    }

    #[Override]
    public function normalize(string $model, array $rawPayload, bool $confirmed = true): NormalizedUsage
    {
        PayloadCounterReader::requireAny($rawPayload, 'input_tokens', 'prompt_tokens');
        PayloadCounterReader::requireAny($rawPayload, 'output_tokens', 'completion_tokens');
        foreach (['input_tokens_details', 'output_tokens_details', 'prompt_tokens_details', 'completion_tokens_details'] as $key) {
            if (array_key_exists($key, $rawPayload) && ! is_array($rawPayload[$key])) {
                throw new InvalidArgumentException('Invalid token details.');
            }
        }

        $prompt = PayloadCounterReader::counter(
            $rawPayload,
            array_key_exists('input_tokens', $rawPayload) ? 'input_tokens' : 'prompt_tokens',
        );
        $completion = PayloadCounterReader::counter(
            $rawPayload,
            array_key_exists('output_tokens', $rawPayload) ? 'output_tokens' : 'completion_tokens',
        );

        $inputDetails = PayloadCounterReader::nestedMap(
            $rawPayload,
            array_key_exists('input_tokens_details', $rawPayload) ? 'input_tokens_details' : 'prompt_tokens_details',
        );
        $outputDetails = PayloadCounterReader::nestedMap(
            $rawPayload,
            array_key_exists('output_tokens_details', $rawPayload) ? 'output_tokens_details' : 'completion_tokens_details',
        );

        $cached = PayloadCounterReader::counter($inputDetails, 'cached_tokens');
        $audioInMs = PayloadCounterReader::counter($inputDetails, 'audio_ms');
        $reasoning = PayloadCounterReader::counter($outputDetails, 'reasoning_tokens');
        $audioOutMs = PayloadCounterReader::counter($outputDetails, 'audio_ms');

        if ($cached > $prompt || $reasoning > $completion) {
            return new NormalizedUsage(unknown: true, usageConfirmed: false);
        }

        return new NormalizedUsage(
            provider: 'openai',
            model: $model,
            uncachedInputTokens: $prompt - $cached,
            cachedInputTokens: $cached,
            outputTokens: $completion - $reasoning,
            reasoningTokens: $reasoning,
            audioInputMs: $audioInMs,
            audioOutputMs: $audioOutMs,
            usageConfirmed: $confirmed,
        );
    }
}
