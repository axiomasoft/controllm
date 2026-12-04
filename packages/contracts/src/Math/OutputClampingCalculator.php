<?php

declare(strict_types=1);

namespace ControLLM\Contracts\Math;

use ControLLM\Contracts\Data\ModelSpec;
use ControLLM\Contracts\Data\UpperBoundPlan;
use ControLLM\Contracts\Data\UpperBoundRequest;
use ControLLM\Contracts\Exceptions\UnprovableUpperBoundException;

final readonly class OutputClampingCalculator
{
    public function clamp(UpperBoundRequest $request, ModelSpec $model): UpperBoundPlan
    {
        $caps = $model->capabilities;
        if ($caps === null) {
            throw new UnprovableUpperBoundException('Model capabilities are required for upper-bound clamping.');
        }

        if (
            $request->promptTokens < 0
            || $request->promptTokens >= $caps->maxContextTokens
            || $caps->maxOutputTokens < 1
            || $request->requestedMaxOutputTokens < 1
        ) {
            throw new UnprovableUpperBoundException('The model cannot prove the requested generation bounds.');
        }

        $hardMax = min($caps->maxOutputTokens, $caps->maxContextTokens - $request->promptTokens);
        if ($request->requestedCombinedCap !== null) {
            $hardMax = min($hardMax, $request->requestedCombinedCap);
        }
        if ($hardMax < 1) {
            throw new UnprovableUpperBoundException('Remaining context window cannot fit at least one output token.');
        }

        $effectiveReasoning = 0;
        if ($caps->supportsReasoning) {
            if (!$caps->jointOutputAndReasoningCap && $caps->maxReasoningTokens === 0) {
                throw new UnprovableUpperBoundException('Model supports reasoning without a provable reasoning token cap.');
            }
            $maxReasoning = $caps->maxReasoningTokens > 0
                ? min($caps->maxReasoningTokens, $hardMax - 1)
                : ($hardMax - 1);
            $effectiveReasoning = max(0, min($request->requestedMaxReasoningTokens ?? 0, $maxReasoning));
        }

        $remainingForOutput = $caps->jointOutputAndReasoningCap
            ? max(1, $hardMax - $effectiveReasoning)
            : $hardMax;

        $effectiveOutput = max(1, min($request->requestedMaxOutputTokens, $remainingForOutput));

        return new UpperBoundPlan(
            effectiveMaxOutputTokens: $effectiveOutput,
            effectiveMaxReasoningTokens: $effectiveReasoning,
            effectiveCombinedCap: $effectiveOutput + $effectiveReasoning,
        );
    }
}
