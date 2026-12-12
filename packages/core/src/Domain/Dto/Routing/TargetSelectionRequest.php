<?php

declare(strict_types=1);

namespace ControLlm\Domain\Dto\Routing;

use ControLlm\Contracts\Prompts\LlmPurpose;
use ControLlm\Domain\Enums\ComplexityTier;
use InvalidArgumentException;
use Packman\Attributes\Api;

/**
 * Input specification for SmartTargetResolver::resolve().
 */
#[Api(since: '1.0')]
final readonly class TargetSelectionRequest
{
    public string $purposeValue;

    public string $tierValue;

    /**
     * @param  list<string>  $excludedAccountIds
     * @param  list<string>  $excludedTargetIds
     */
    public function __construct(
        public string $docType,
        public LlmPurpose|string $purpose,
        public ComplexityTier|string $tier = ComplexityTier::Any,
        public bool $requiresRawPdfVision = false,
        public int $estimatedInputTokens = 0,
        public int $estimatedOutputTokens = 0,
        public int $pageCount = 1,
        public int $expectedPrefixReuses = 2,
        public array $excludedAccountIds = [],
        public ?string $preferredMode = null,
        public bool $isBackgroundRun = false,
        public bool $isScanned = false,
        public bool $hasNonApiStepsInPlan = false,
        public ?string $spendScopeKey = null,
        public array $excludedTargetIds = [],
    ) {
        if ($docType === '') {
            throw new InvalidArgumentException('TargetSelectionRequest requires non-empty docType.');
        }
        $purposeValue = $purpose instanceof LlmPurpose ? $purpose->value : $purpose;
        if ($purposeValue === '') {
            throw new InvalidArgumentException('TargetSelectionRequest requires non-empty purpose.');
        }
        $tierValue = $tier instanceof ComplexityTier ? $tier->value : $tier;
        if ($tierValue === '') {
            throw new InvalidArgumentException('TargetSelectionRequest requires non-empty tier.');
        }
        if ($estimatedInputTokens < 0 || $estimatedOutputTokens < 0) {
            throw new InvalidArgumentException('Token estimates must be non-negative.');
        }
        if ($pageCount < 1) {
            throw new InvalidArgumentException('Page count must be at least 1.');
        }
        if ($expectedPrefixReuses < 0) {
            throw new InvalidArgumentException('Expected prefix reuses must be non-negative.');
        }

        $this->purposeValue = $purposeValue;
        $this->tierValue = $tierValue;
    }

    public function withExcludedAccountId(string $accountId): self
    {
        if (in_array($accountId, $this->excludedAccountIds, true)) {
            return $this;
        }

        return new self(
            docType: $this->docType,
            purpose: $this->purpose,
            tier: $this->tier,
            requiresRawPdfVision: $this->requiresRawPdfVision,
            estimatedInputTokens: $this->estimatedInputTokens,
            estimatedOutputTokens: $this->estimatedOutputTokens,
            pageCount: $this->pageCount,
            expectedPrefixReuses: $this->expectedPrefixReuses,
            excludedAccountIds: [...$this->excludedAccountIds, $accountId],
            preferredMode: $this->preferredMode,
            isBackgroundRun: $this->isBackgroundRun,
            isScanned: $this->isScanned,
            hasNonApiStepsInPlan: $this->hasNonApiStepsInPlan,
            spendScopeKey: $this->spendScopeKey,
            excludedTargetIds: $this->excludedTargetIds,
        );
    }

    public function withExcludedTargetId(string $targetId): self
    {
        if (in_array($targetId, $this->excludedTargetIds, true)) {
            return $this;
        }

        return new self(
            docType: $this->docType,
            purpose: $this->purpose,
            tier: $this->tier,
            requiresRawPdfVision: $this->requiresRawPdfVision,
            estimatedInputTokens: $this->estimatedInputTokens,
            estimatedOutputTokens: $this->estimatedOutputTokens,
            pageCount: $this->pageCount,
            expectedPrefixReuses: $this->expectedPrefixReuses,
            excludedAccountIds: $this->excludedAccountIds,
            preferredMode: $this->preferredMode,
            isBackgroundRun: $this->isBackgroundRun,
            isScanned: $this->isScanned,
            hasNonApiStepsInPlan: $this->hasNonApiStepsInPlan,
            spendScopeKey: $this->spendScopeKey,
            excludedTargetIds: [...$this->excludedTargetIds, $targetId],
        );
    }
}
