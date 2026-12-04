<?php

declare(strict_types=1);

namespace ControLLM\Contracts\Math;

use Brick\Math\BigInteger;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;
use ControLLM\Contracts\Data\CreditPolicy;
use ControLLM\Contracts\Data\DualValuation;
use ControLLM\Contracts\Data\NormalizedUsage;
use ControLLM\Contracts\Data\RateCardSnapshot;
use ControLLM\Contracts\Data\ValuationAmount;
use ControLLM\Contracts\Exceptions\UnprovableUpperBoundException;

final readonly class DualValuationCalculator
{
    public function ceilMs(int $ms, int $granularitySeconds = 60): int
    {
        if ($ms <= 0) {
            return 0;
        }

        return intdiv($ms + 999, 1000);
    }

    public function evaluate(
        NormalizedUsage $usage,
        RateCardSnapshot $card,
        CreditPolicy $policy,
        bool $estimated = false,
    ): DualValuation {
        $entry = $card->entryFor($usage->provider, $usage->model);
        if ($entry === null) {
            throw new UnprovableUpperBoundException(sprintf(
                'Rate card "%s" has no entry for "%s:%s".',
                $card->cardId,
                $usage->provider,
                $usage->model,
            ));
        }

        $million = BigInteger::of(1_000_000);
        $minuteMs = BigInteger::of(60_000);

        $totalMicros = BigRational::zero()
            ->plus(BigRational::of($usage->textInputTokens)->multipliedBy($entry->textInputMicrosPerMillion)->dividedBy($million))
            ->plus(BigRational::of($usage->textOutputTokens)->multipliedBy($entry->textOutputMicrosPerMillion)->dividedBy($million))
            ->plus(BigRational::of($usage->cachedInputTokens)->multipliedBy($entry->cachedInputMicrosPerMillion)->dividedBy($million))
            ->plus(BigRational::of($usage->reasoningTokens)->multipliedBy($entry->reasoningMicrosPerMillion)->dividedBy($million))
            ->plus(BigRational::of($usage->cacheWriteTokens)->multipliedBy($entry->cacheWriteMicrosPerMillion)->dividedBy($million))
            ->plus(BigRational::of($usage->audioInputMs)->multipliedBy($entry->audioInputMicrosPerMinute)->dividedBy($minuteMs))
            ->plus(BigRational::of($usage->audioOutputMs)->multipliedBy($entry->audioOutputMicrosPerMinute)->dividedBy($minuteMs))
            ->plus(BigRational::of($usage->imageInputUnits)->multipliedBy($entry->imageInputMicrosPerUnit))
            ->plus(BigRational::of($usage->imageOutputUnits)->multipliedBy($entry->imageOutputMicrosPerUnit))
            ->plus(BigRational::of($usage->documentPages)->multipliedBy($entry->documentPageMicrosPerUnit))
            ->plus(BigRational::of($usage->embeddingTokens)->multipliedBy($entry->embeddingMicrosPerMillion)->dividedBy($million))
            ->plus(BigRational::of($usage->requestCount)->multipliedBy($entry->perRequestSurchargeMicros));

        $totalMicrosInt = (string) self::ceilRational($totalMicros);

        $scaleFactor = BigInteger::ten()->power($policy->creditScale);
        $creditsRational = $totalMicros
            ->multipliedBy($policy->creditsPerUsdNumerator)
            ->multipliedBy($scaleFactor)
            ->dividedBy($policy->creditsPerUsdDenominator);

        $creditsMinor = (string) self::ceilRational($creditsRational);

        return new DualValuation(
            amount: new ValuationAmount($creditsMinor, $policy->creditScale),
            providerCostMicros: $totalMicrosInt,
            usdCostMicros: $totalMicrosInt,
            estimated: $estimated,
        );
    }

    private static function ceilRational(BigRational $rational): BigInteger
    {
        return $rational->getNumerator()->dividedBy($rational->getDenominator(), RoundingMode::CEILING);
    }
}
