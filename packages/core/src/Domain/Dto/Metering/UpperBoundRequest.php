<?php

declare(strict_types=1);

namespace ControLlm\Domain\Dto\Metering;

use ControLlm\Application\Metering\MeteringMath;
use ControLlm\Domain\Enums\Modality;
use InvalidArgumentException;
use Packman\Attributes\Api;

/**
 * Pre-flight clamping and upper-bound reservation request.
 */
#[Api(since: '1.3')]
final readonly class UpperBoundRequest
{
    public int $inputTokensUpper;

    public int $cachedInputTokensUpper;

    public int $cacheWriteTokensUpper;

    public int $audioInputMsUpper;

    public int $audioOutputMsUpper;

    public int $imageUnitsUpper;

    public int $embeddingTokensUpper;

    public int $ocrPagesUpper;

    public int $cacheStorageTokenHoursUpper;

    /** @param list<Modality> $provenModalities */
    public function __construct(
        public string $provider = 'unknown',
        public string $model = 'unknown',
        public int $promptTokens = 0,
        public int $cachedInputTokens = 0,
        public int $cacheWriteTokens = 0,
        public ?int $requestedMaxOutputTokens = null,
        public int $requestedMaxReasoningTokens = 0,
        public int $expectedAudioInputMs = 0,
        public int $expectedAudioOutputMs = 0,
        public int $expectedImageInputCount = 0,
        public int $expectedImageOutputCount = 0,
        public int $expectedDocumentPages = 0,
        public int $expectedEmbeddingTokens = 0,
        public ?int $requestedCombinedCap = null,
        public ?UsageUpperBounds $bounds = null,
        public int $safetyMarginBps = 10_000,
        public int $inputTokenizerOverheadBps = 10_000,
        public bool $hardStop = true,
        public ?ModelCapabilities $capabilities = null,
        public array $provenModalities = [],
        ?int $inputTokensUpper = null,
        ?int $cachedInputTokensUpper = null,
        ?int $cacheWriteTokensUpper = null,
        ?int $audioInputMsUpper = null,
        ?int $audioOutputMsUpper = null,
        ?int $imageUnitsUpper = null,
        ?int $embeddingTokensUpper = null,
        ?int $ocrPagesUpper = null,
        ?int $cacheStorageTokenHoursUpper = null,
    ) {
        if ($safetyMarginBps < 1 || $safetyMarginBps > 10_000 || $inputTokenizerOverheadBps < 10_000) {
            throw new InvalidArgumentException('Invalid pre-flight margin or tokenizer overhead.');
        }

        MeteringMath::nonNegativeCounter($promptTokens, 'promptTokens');
        MeteringMath::nonNegativeCounter($cachedInputTokens, 'cachedInputTokens');
        MeteringMath::nonNegativeCounter($cacheWriteTokens, 'cacheWriteTokens');
        if ($requestedMaxOutputTokens !== null) {
            MeteringMath::nonNegativeCounter($requestedMaxOutputTokens, 'requestedMaxOutputTokens');
        }
        MeteringMath::nonNegativeCounter($requestedMaxReasoningTokens, 'requestedMaxReasoningTokens');
        MeteringMath::nonNegativeCounter($expectedAudioInputMs, 'expectedAudioInputMs');
        MeteringMath::nonNegativeCounter($expectedAudioOutputMs, 'expectedAudioOutputMs');
        MeteringMath::nonNegativeCounter($expectedImageInputCount, 'expectedImageInputCount');
        MeteringMath::nonNegativeCounter($expectedImageOutputCount, 'expectedImageOutputCount');
        MeteringMath::nonNegativeCounter($expectedDocumentPages, 'expectedDocumentPages');
        MeteringMath::nonNegativeCounter($expectedEmbeddingTokens, 'expectedEmbeddingTokens');
        if ($requestedCombinedCap !== null) {
            MeteringMath::nonNegativeCounter($requestedCombinedCap, 'requestedCombinedCap');
        }

        $imageUnits = MeteringMath::addBounded($expectedImageInputCount, $expectedImageOutputCount, MeteringMath::MAX_COUNTER, 'image units');
        $this->inputTokensUpper = MeteringMath::nonNegativeCounter($inputTokensUpper ?? $bounds->uncachedInputTokens ?? $promptTokens, 'inputTokensUpper');
        $this->cachedInputTokensUpper = MeteringMath::nonNegativeCounter($cachedInputTokensUpper ?? $bounds->cachedInputTokens ?? $cachedInputTokens, 'cachedInputTokensUpper');
        $this->cacheWriteTokensUpper = MeteringMath::nonNegativeCounter($cacheWriteTokensUpper ?? $bounds->cacheWriteTokens ?? $cacheWriteTokens, 'cacheWriteTokensUpper');
        $this->audioInputMsUpper = MeteringMath::nonNegativeCounter($audioInputMsUpper ?? $bounds->audioInputMs ?? $expectedAudioInputMs, 'audioInputMsUpper');
        $this->audioOutputMsUpper = MeteringMath::nonNegativeCounter($audioOutputMsUpper ?? $bounds->audioOutputMs ?? $expectedAudioOutputMs, 'audioOutputMsUpper');
        $this->imageUnitsUpper = MeteringMath::nonNegativeCounter($imageUnitsUpper ?? $bounds->imageUnits ?? $imageUnits, 'imageUnitsUpper');
        $this->embeddingTokensUpper = MeteringMath::nonNegativeCounter($embeddingTokensUpper ?? $bounds->embeddingTokens ?? $expectedEmbeddingTokens, 'embeddingTokensUpper');
        $this->ocrPagesUpper = MeteringMath::nonNegativeCounter($ocrPagesUpper ?? $bounds->ocrPages ?? $expectedDocumentPages, 'ocrPagesUpper');
        $this->cacheStorageTokenHoursUpper = MeteringMath::nonNegativeCounter($cacheStorageTokenHoursUpper ?? $bounds->cacheStorageTokenHours ?? 0, 'cacheStorageTokenHoursUpper');
    }
}
