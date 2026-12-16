<?php

declare(strict_types=1);

namespace ControLlm\Domain\Dto\Metering;

use ControLlm\Application\Metering\MeteringMath;
use Packman\Attributes\Api;

/**
 * Output and reasoning token clamping decision computed against remaining credits.
 */
#[Api(since: '1.3')]
final readonly class ClampingPlan
{
    public int $maxOutputTokens;

    public int $maxReasoningTokens;

    /** @var numeric-string */
    public string $estimatedCreditsMinor;

    public function __construct(
        public bool $admitted = true,
        int $maxOutputTokens = 0,
        int $maxReasoningTokens = 0,
        string $estimatedCreditsMinor = '0',
        public ?string $reason = null,
        public ?NormalizedUsage $upperBoundUsage = null,
        public bool $clampedByModelLimit = false,
    ) {
        $this->maxOutputTokens = MeteringMath::nonNegativeCounter($maxOutputTokens, 'maxOutputTokens');
        $this->maxReasoningTokens = MeteringMath::nonNegativeCounter($maxReasoningTokens, 'maxReasoningTokens');
        $this->estimatedCreditsMinor = MeteringMath::assertMaxCreditsMinor($estimatedCreditsMinor);
    }
}
