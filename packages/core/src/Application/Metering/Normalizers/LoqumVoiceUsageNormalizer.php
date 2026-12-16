<?php

declare(strict_types=1);

namespace ControLlm\Application\Metering\Normalizers;

use ControLlm\Application\Metering\MeteringMath;
use ControLlm\Contracts\Metering\UsageNormalizer;
use ControLlm\Domain\Dto\Metering\AttemptBinding;
use ControLlm\Domain\Dto\Metering\ModelSpec;
use ControLlm\Domain\Dto\Metering\NormalizedUsage;
use ControLlm\Domain\Dto\Metering\UsageReceipt;
use InvalidArgumentException;
use Override;
use Packman\Attributes\Api;

/**
 * Normalizes voice/audio transcription and synthesis usage payloads with exact millisecond ceiling.
 */
#[Api(since: '1.3')]
final readonly class LoqumVoiceUsageNormalizer implements UsageNormalizer
{
    #[Override]
    public function supports(string $provider): bool
    {
        return in_array($provider, ['loqum', 'voice', 'loqum_voice'], true);
    }

    #[Override]
    public function normalizeReceipt(array|string $rawPayload, ModelSpec $spec, AttemptBinding $binding): UsageReceipt
    {
        return UsageNormalizerRegistry::fromCounters($this, $rawPayload, $spec, $binding);
    }

    #[Override]
    public function normalize(string $model, array $rawPayload, bool $confirmed = true): NormalizedUsage
    {
        PayloadCounterReader::requireAny($rawPayload, 'audio_input_ms', 'audio_output_ms', 'input_duration_seconds', 'output_duration_seconds');

        return new NormalizedUsage(
            provider: 'loqum',
            model: $model,
            uncachedInputTokens: PayloadCounterReader::counter($rawPayload, 'transcript_input_tokens'),
            outputTokens: PayloadCounterReader::counter($rawPayload, 'transcript_output_tokens'),
            audioInputMs: self::durationMs($rawPayload, 'audio_input_ms', 'input_duration_seconds'),
            audioOutputMs: self::durationMs($rawPayload, 'audio_output_ms', 'output_duration_seconds'),
            usageConfirmed: $confirmed,
        );
    }

    /** @param array<string, mixed> $payload */
    private static function durationMs(array $payload, string $milliseconds, string $seconds): int
    {
        if (array_key_exists($milliseconds, $payload)) {
            return PayloadCounterReader::counter($payload, $milliseconds);
        }
        if (! array_key_exists($seconds, $payload)) {
            return 0;
        }
        $value = $payload[$seconds];
        if (! is_string($value) && ! is_int($value)) {
            throw new InvalidArgumentException('Expected exact seconds.');
        }

        return MeteringMath::toInt64Checked(MeteringMath::ceilMs((string) $value));
    }
}
