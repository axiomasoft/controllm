<?php

declare(strict_types=1);

namespace ControLlm\Domain\Dto\Metering;

use ControLlm\Application\Metering\MeteringMath;
use Packman\Attributes\Api;

/**
 * Hard token and modality bounds supported by a target model for pre-flight output clamping.
 */
#[Api(since: '1.3')]
final readonly class ModelCapabilities
{
    public int $hardMaxOutputTokens;

    public bool $supportsMaxReasoningTokens;

    public function __construct(
        public int $maxContextTokens,
        public int $maxOutputTokens,
        public bool $supportsMaxOutputTokens = true,
        public bool $supportsReasoning = false,
        public int $maxReasoningTokens = 0,
        public bool $jointOutputAndReasoningCap = false,
        public bool $supportsAudio = false,
        public bool $supportsImages = false,
        public bool $supportsDocuments = false,
        public bool $supportsEmbeddings = false,
        ?bool $supportsMaxReasoningTokens = null,
    ) {
        MeteringMath::nonNegativeCounter($maxContextTokens, 'maxContextTokens');
        $this->hardMaxOutputTokens = MeteringMath::nonNegativeCounter($maxOutputTokens, 'maxOutputTokens');
        $this->supportsMaxReasoningTokens = $supportsMaxReasoningTokens ?? $supportsReasoning;
        MeteringMath::nonNegativeCounter($maxReasoningTokens, 'maxReasoningTokens');
    }
}
