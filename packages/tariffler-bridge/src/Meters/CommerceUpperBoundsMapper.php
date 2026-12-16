<?php

declare(strict_types=1);

namespace ControLlm\TarifflerBridge\Meters;

use ControLlm\Application\Metering\MeteringMath;
use ControLlm\Domain\Dto\Metering\ClampingPlan;
use ControLlm\Domain\Dto\Metering\UpperBoundRequest;
use ControLlm\Domain\Enums\Modality;
use ControLlm\Errors\UnprovableUpperBoundException;
use InvalidArgumentException;
use Packman\Attributes\Api;

/**
 * Bidirectional mapper between Tariffler wire upper-bound maps and {@see UpperBoundRequest}.
 */
#[Api(since: '1.3')]
final class CommerceUpperBoundsMapper
{
    /** @var array<string, string> */
    private const array FIELDS = [
        'uncached_input_tokens' => 'inputTokensUpper',
        'cached_input_tokens' => 'cachedInputTokensUpper',
        'cache_write_tokens' => 'cacheWriteTokensUpper',
        'output_tokens' => 'requestedMaxOutputTokens',
        'reasoning_tokens' => 'requestedMaxReasoningTokens',
        'audio_input_ms' => 'audioInputMsUpper',
        'audio_output_ms' => 'audioOutputMsUpper',
        'image_units' => 'imageUnitsUpper',
        'embedding_tokens' => 'embeddingTokensUpper',
        'ocr_pages' => 'ocrPagesUpper',
        'cache_storage_token_hours' => 'cacheStorageTokenHoursUpper',
    ];

    /** @return list<string> */
    public static function dimensions(): array
    {
        return array_keys(self::FIELDS);
    }

    /** @param array<string, mixed> $upperBounds */
    public static function fromWire(array $upperBounds, int $inputTokenizerOverheadBps = 10_000): UpperBoundRequest
    {
        self::validateCounters($upperBounds);
        $missing = array_diff_key(self::FIELDS, $upperBounds);
        if ($missing !== []) {
            throw new UnprovableUpperBoundException('Missing upper bounds: '.implode(', ', array_keys($missing)));
        }

        return new UpperBoundRequest(
            requestedMaxOutputTokens: self::readWireInt($upperBounds, 'output_tokens'),
            requestedMaxReasoningTokens: self::readWireInt($upperBounds, 'reasoning_tokens'),
            inputTokenizerOverheadBps: $inputTokenizerOverheadBps,
            provenModalities: Modality::cases(),
            inputTokensUpper: self::readWireInt($upperBounds, 'uncached_input_tokens'),
            cachedInputTokensUpper: self::readWireInt($upperBounds, 'cached_input_tokens'),
            cacheWriteTokensUpper: self::readWireInt($upperBounds, 'cache_write_tokens'),
            audioInputMsUpper: self::readWireInt($upperBounds, 'audio_input_ms'),
            audioOutputMsUpper: self::readWireInt($upperBounds, 'audio_output_ms'),
            imageUnitsUpper: self::readWireInt($upperBounds, 'image_units'),
            embeddingTokensUpper: self::readWireInt($upperBounds, 'embedding_tokens'),
            ocrPagesUpper: self::readWireInt($upperBounds, 'ocr_pages'),
            cacheStorageTokenHoursUpper: self::readWireInt($upperBounds, 'cache_storage_token_hours'),
        );
    }

    /** @return array<string, int> */
    public static function toWire(UpperBoundRequest $request, ?ClampingPlan $plan = null): array
    {
        if ($plan !== null && ! $plan->admitted) {
            throw new UnprovableUpperBoundException('A denied clamping plan has no effective upper bounds.');
        }

        $outputTokens = $plan->maxOutputTokens ?? $request->requestedMaxOutputTokens ?? throw new UnprovableUpperBoundException('Missing upper bound: output_tokens');

        return [
            'uncached_input_tokens' => $request->inputTokensUpper,
            'cached_input_tokens' => $request->cachedInputTokensUpper,
            'cache_write_tokens' => $request->cacheWriteTokensUpper,
            'output_tokens' => $outputTokens,
            'reasoning_tokens' => $plan->maxReasoningTokens ?? $request->requestedMaxReasoningTokens,
            'audio_input_ms' => $request->audioInputMsUpper,
            'audio_output_ms' => $request->audioOutputMsUpper,
            'image_units' => $request->imageUnitsUpper,
            'embedding_tokens' => $request->embeddingTokensUpper,
            'ocr_pages' => $request->ocrPagesUpper,
            'cache_storage_token_hours' => $request->cacheStorageTokenHoursUpper,
        ];
    }

    /**
     * @param  array<string, mixed>  $fact
     *
     * @phpstan-assert array<string, int|numeric-string> $fact
     */
    public static function validateCounters(array $fact): void
    {
        if ($fact === []) {
            throw new InvalidArgumentException('An AI credit fact must contain at least one counter, including for zero usage.');
        }

        foreach ($fact as $key => $value) {
            if (! isset(self::FIELDS[$key])) {
                throw new InvalidArgumentException('Unknown AI credit counter: '.$key);
            }
            if (is_string($value)) {
                $value = MeteringMath::nonNegativeIntString($value, $key);
                if (bccomp($value, (string) MeteringMath::MAX_COUNTER, 0) > 0) {
                    throw new InvalidArgumentException('AI credit counter exceeds its supported range: '.$key);
                }
                $value = (int) $value;
            }
            if (! is_int($value)) {
                throw new InvalidArgumentException('AI credit counter must be a non-negative integer: '.$key);
            }
            MeteringMath::nonNegativeCounter($value, $key);
        }
    }

    /** @param array<string, mixed> $upperBounds */
    private static function readWireInt(array $upperBounds, string $key): int
    {
        $value = $upperBounds[$key] ?? null;
        if (! is_int($value)) {
            throw new InvalidArgumentException('Wire upper bounds require integer counters: '.$key);
        }

        return $value;
    }
}
