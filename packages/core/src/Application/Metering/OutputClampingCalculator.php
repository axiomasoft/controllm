<?php

declare(strict_types=1);

namespace ControLlm\Application\Metering;

use ControLlm\Domain\Dto\Metering\ClampingPlan;
use ControLlm\Domain\Dto\Metering\CreditPolicy;
use ControLlm\Domain\Dto\Metering\NormalizedUsage;
use ControLlm\Domain\Dto\Metering\RateCardSnapshot;
use ControLlm\Domain\Dto\Metering\UpperBoundRequest;
use ControLlm\Errors\UnprovableUpperBoundException;
use InvalidArgumentException;
use Packman\Attributes\Api;

/**
 * Joint output and reasoning token clamping calculator bounded by remaining AI credits and model caps.
 */
#[Api(since: '1.3')]
final readonly class OutputClampingCalculator
{
    public function __construct(
        private DualValuationCalculator $calculator = new DualValuationCalculator,
    ) {}

    public function clamp(
        RateCardSnapshot $card,
        CreditPolicy $policy,
        UpperBoundRequest $request,
        string $availableCreditsMinor,
    ): ClampingPlan {
        $available = MeteringMath::nonNegativeIntString($availableCreditsMinor, 'availableCreditsMinor');
        if ($request->inputTokenizerOverheadBps > 15_000) {
            throw new InvalidArgumentException('Tokenizer overhead exceeds 15000 bps.');
        }

        $caps = $request->capabilities ?? throw new UnprovableUpperBoundException('Missing model capabilities.');
        $entry = $card->entry;
        $paid = DualValuationCalculator::assertProvenModalities($entry, $policy, $request->provenModalities);
        $joint = $entry->thinkingIncludedInOutput;
        $outputControl = $entry->supportsMaxOutputTokens && $caps->supportsMaxOutputTokens;
        $reasoningControl = $entry->supportsMaxReasoningTokens && $caps->supportsMaxReasoningTokens;

        if ($request->hardStop) {
            if ($joint && isset($paid['reasoning']) && ! $outputControl) {
                return new ClampingPlan(admitted: false, reason: 'unclampable_joint_output_reasoning_under_hard_stop');
            }
            if (isset($paid['output']) && ! $outputControl) {
                return new ClampingPlan(admitted: false, reason: 'unclampable_output_under_hard_stop');
            }
            if (! $joint && isset($paid['reasoning']) && ! $reasoningControl) {
                return new ClampingPlan(admitted: false, reason: 'unclampable_reasoning_under_hard_stop');
            }
        }

        $scaleInput = static fn (int $tokens): int => MeteringMath::toInt64Checked(
            MeteringMath::ceilDiv(bcmul((string) $tokens, (string) $request->inputTokenizerOverheadBps, 0), '10000'),
        );

        $uncachedIn = $scaleInput($request->inputTokensUpper);
        $cachedIn = $scaleInput($request->cachedInputTokensUpper);
        $cacheWrite = $scaleInput($request->cacheWriteTokensUpper);

        $usage = static fn (int $out, int $reason): NormalizedUsage => new NormalizedUsage(
            uncachedInputTokens: $uncachedIn,
            cachedInputTokens: $cachedIn,
            cacheWriteTokens: $cacheWrite,
            outputTokens: $out,
            reasoningTokens: $reason,
            audioInputMs: $request->audioInputMsUpper,
            audioOutputMs: $request->audioOutputMsUpper,
            imageUnits: $request->imageUnitsUpper,
            embeddingTokens: $request->embeddingTokensUpper,
            ocrPages: $request->ocrPagesUpper,
            cacheStorageTokenHours: $request->cacheStorageTokenHoursUpper,
            usageConfirmed: false,
        );

        $baseline = $this->calculator->evaluate($card, $usage(0, 0), $policy, estimated: true);
        $fixedCredits = $baseline->billableCreditsMinor ?? throw new InvalidArgumentException('Missing fixed valuation.');
        if (bccomp($available, $fixedCredits, 0) < 0) {
            return new ClampingPlan(admitted: false, estimatedCreditsMinor: $fixedCredits, reason: 'insufficient_credits_for_input');
        }

        $surplus = bcsub($available, $fixedCredits, 0);
        $target = bcadd($fixedCredits, bcdiv(bcmul($surplus, (string) $request->safetyMarginBps, 0), '10000', 0), 0);

        $outputCap = $caps->hardMaxOutputTokens;
        if ($joint) {
            $outputCap = min($request->requestedCombinedCap ?? $outputCap, $outputCap);
        }
        $requestedOutput = $request->requestedMaxOutputTokens ?? $outputCap;
        $maxOut = min($requestedOutput, $outputCap);
        $reasoningCap = $joint ? $outputCap : ($reasoningControl ? $caps->maxReasoningTokens : 0);
        $maxReason = min($request->requestedMaxReasoningTokens, $reasoningCap);
        $sum = bcadd((string) $maxOut, (string) $maxReason, 0);
        $high = $joint && bccomp($sum, (string) $outputCap, 0) > 0 ? (string) $outputCap : $sum;
        $low = '0';
        $bestOut = 0;
        $bestReason = 0;
        $bestCredits = $fixedCredits;

        while (bccomp($low, $high, 0) < 0) {
            $mid = MeteringMath::ceilDiv(bcadd($low, $high, 0), '2');
            $visible = MeteringMath::ceilDiv(bcmul($mid, (string) $maxOut, 0), $sum);
            $out = MeteringMath::toInt64Checked($visible);
            $reason = MeteringMath::toInt64Checked(bcsub($mid, $visible, 0));
            $probe = $this->calculator->evaluate($card, $usage($out, $reason), $policy);
            $credits = $probe->billableCreditsMinor ?? throw new InvalidArgumentException('Missing upper-bound valuation.');

            if (bccomp($credits, $target, 0) <= 0
                && bccomp($credits, MeteringMath::MAX_CREDITS_MINOR, 0) <= 0
                && bccomp($probe->providerCostMicros, (string) MeteringMath::MAX_PROVIDER_COST_MICROS, 0) <= 0) {
                $low = $mid;
                $bestOut = $out;
                $bestReason = $reason;
                $bestCredits = $credits;
            } else {
                $high = bcsub($mid, '1', 0);
            }
        }

        if ($request->hardStop && $requestedOutput > 0 && $bestOut === 0) {
            return new ClampingPlan(admitted: false, estimatedCreditsMinor: $fixedCredits, reason: 'insufficient_credits_for_output');
        }

        $clamped = $bestOut < $requestedOutput || $bestReason < $request->requestedMaxReasoningTokens;

        return new ClampingPlan(
            admitted: true,
            maxOutputTokens: $bestOut,
            maxReasoningTokens: $bestReason,
            estimatedCreditsMinor: $bestCredits,
            reason: $clamped ? 'clamped_to_remaining_credits' : 'within_budget',
            upperBoundUsage: $usage($bestOut, $bestReason),
            clampedByModelLimit: $clamped,
        );
    }
}
