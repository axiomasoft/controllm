<?php

declare(strict_types=1);

namespace ControLlm\Domain\Dto\Metering;

use ControLlm\Application\Metering\MeteringMath;
use ControLlm\Domain\Enums\Modality;
use Packman\Attributes\Api;

/**
 * Proven pre-flight usage upper bounds across all billable modalities.
 */
#[Api(since: '1.3')]
final readonly class UsageUpperBounds
{
    /** @param list<Modality> $provenModalities */
    public function __construct(
        public int $uncachedInputTokens = 0,
        public int $cachedInputTokens = 0,
        public int $cacheWriteTokens = 0,
        public int $outputTokens = 0,
        public int $reasoningTokens = 0,
        public int $audioInputMs = 0,
        public int $audioOutputMs = 0,
        public int $imageUnits = 0,
        public int $embeddingTokens = 0,
        public int $ocrPages = 0,
        public int $cacheStorageTokenHours = 0,
        public array $provenModalities = [],
    ) {
        foreach ([
            $uncachedInputTokens,
            $cachedInputTokens,
            $cacheWriteTokens,
            $outputTokens,
            $reasoningTokens,
            $audioInputMs,
            $audioOutputMs,
            $imageUnits,
            $embeddingTokens,
            $ocrPages,
            $cacheStorageTokenHours,
        ] as $bound) {
            MeteringMath::nonNegativeCounter($bound, 'usage upper bound');
        }
    }
}
