<?php

declare(strict_types=1);

namespace ControLlm\Application\Metering;

use ControLlm\Domain\Dto\Metering\CreditPolicy;
use ControLlm\Domain\Dto\Metering\DualValuation;
use ControLlm\Domain\Dto\Metering\ExplicitModelWeights;
use ControLlm\Domain\Dto\Metering\NormalizedUsage;
use ControLlm\Domain\Dto\Metering\RateCardEntry;
use ControLlm\Domain\Dto\Metering\RateCardSnapshot;
use ControLlm\Domain\Dto\Metering\UsageReceipt;
use ControLlm\Domain\Dto\Metering\UsageUpperBounds;
use ControLlm\Domain\Enums\BillingMode;
use ControLlm\Domain\Enums\ConversionMode;
use ControLlm\Domain\Enums\Modality;
use ControLlm\Domain\Enums\ReceiptOutcome;
use ControLlm\Errors\UnprovableUpperBoundException;
use InvalidArgumentException;
use OverflowException;
use Packman\Attributes\Api;

/**
 * Deterministic 3-mode zero-float BCMath calculator for provider COGS and AI credits.
 */
#[Api(since: '1.3')]
final readonly class DualValuationCalculator
{
    public function evaluate(
        RateCardSnapshot $snapshot,
        NormalizedUsage $usage,
        ?CreditPolicy $policy = null,
        bool $estimated = false,
    ): DualValuation {
        return $this->value($snapshot, $policy ?? $snapshot->creditPolicy, $usage, null, $estimated);
    }

    public function evaluateFromReceipt(RateCardSnapshot $snapshot, UsageReceipt $receipt): DualValuation
    {
        return $this->value(
            $snapshot,
            $snapshot->creditPolicy,
            $receipt->usageVerified ? $receipt->usage : null,
            $receipt,
            false,
        );
    }

    /**
     * Independent rate-card cost projection for comparing verified usage against a wire receipt charge.
     *
     * @return numeric-string|null
     */
    public function rateCardCostMicros(RateCardSnapshot $snapshot, UsageReceipt $receipt): ?string
    {
        $entry = $snapshot->entry;
        if (! in_array($receipt->outcome, [ReceiptOutcome::Success, ReceiptOutcome::BilledError], true)
            || $entry->provider !== $receipt->provider
            || $entry->model !== $receipt->model
            || $entry->billingMode !== $receipt->billingMode
            || ($receipt->confirmedAmount !== null && $receipt->confirmedAmount->currency !== $entry->providerCurrency)) {
            throw new InvalidArgumentException('Receipt does not establish a charge under this rate card.');
        }

        if (! $receipt->usageVerified || $receipt->usage === null || $receipt->usage->hasUnknownCounters()) {
            return null;
        }

        return self::rateCost($entry, $receipt->usage);
    }

    public function evaluateUpperBound(RateCardSnapshot $snapshot, UsageUpperBounds $bounds): DualValuation
    {
        self::assertProvenModalities($snapshot->entry, $snapshot->creditPolicy, $bounds->provenModalities);

        $usage = new NormalizedUsage(
            uncachedInputTokens: $bounds->uncachedInputTokens,
            cachedInputTokens: $bounds->cachedInputTokens,
            cacheWriteTokens: $bounds->cacheWriteTokens,
            outputTokens: $bounds->outputTokens,
            reasoningTokens: $bounds->reasoningTokens,
            audioInputMs: $bounds->audioInputMs,
            audioOutputMs: $bounds->audioOutputMs,
            imageUnits: $bounds->imageUnits,
            embeddingTokens: $bounds->embeddingTokens,
            ocrPages: $bounds->ocrPages,
            cacheStorageTokenHours: $bounds->cacheStorageTokenHours,
            usageConfirmed: false,
        );

        return $this->value($snapshot, $snapshot->creditPolicy, $usage, null, true);
    }

    /**
     * @param  list<Modality|string>  $proofs
     * @return array<string, true> Paid counters requiring a provable upper bound.
     */
    public static function assertProvenModalities(RateCardEntry $entry, CreditPolicy $policy, array $proofs): array
    {
        $tables = [];
        if ($entry->billingMode === BillingMode::MeteredApi) {
            $tables[] = self::providerRates($entry);
        }
        if ($policy->explicitWeights !== null) {
            $tables[] = $policy->explicitWeights;
        }

        $paid = [];
        foreach ($tables as $weights) {
            foreach ([
                'uncached_input' => [$weights->inputPerMillionMinor, Modality::Text],
                'cached_input' => [$weights->cachedInputPerMillionMinor, Modality::Text],
                'cache_write' => [$weights->cacheWritePerMillionMinor, Modality::Text],
                'output' => [$weights->outputPerMillionMinor, Modality::Text],
                'reasoning' => [$entry->thinkingIncludedInOutput ? $weights->outputPerMillionMinor : $weights->reasoningPerMillionMinor, Modality::Reasoning],
                'embedding' => [$weights->embeddingPerMillionMinor, Modality::Embedding],
                'audio_input' => [$weights->audioInputPerMinuteMinor, Modality::AudioIn],
                'audio_output' => [$weights->audioOutputPerMinuteMinor, Modality::AudioOut],
                'image' => [$weights->perImageMinor, Modality::Image],
                'ocr' => [$weights->perOcrPageMinor, Modality::Ocr],
                'cache_storage' => [$weights->storagePerTokenHourMinor, Modality::CacheStorage],
            ] as $counter => [$rate, $group]) {
                if ($rate === 0) {
                    continue;
                }
                if (! in_array($group, $proofs, true) && ! in_array($counter, $proofs, true)) {
                    throw new UnprovableUpperBoundException('unprovable_modality_bound:'.$counter);
                }
                $paid[$counter] = true;
            }
        }

        return $paid;
    }

    public function assertPreFlightBounds(DualValuation $valuation): void
    {
        if (bccomp($valuation->providerCostMicros, (string) MeteringMath::MAX_PROVIDER_COST_MICROS, 0) > 0
            || ($valuation->billableCreditsMinor !== null && bccomp($valuation->billableCreditsMinor, MeteringMath::MAX_CREDITS_MINOR, 0) > 0)) {
            throw new OverflowException('Valuation exceeds pre-flight limits.');
        }
    }

    private function value(
        RateCardSnapshot $snapshot,
        CreditPolicy $policy,
        ?NormalizedUsage $usage,
        ?UsageReceipt $receipt,
        bool $estimated,
    ): DualValuation {
        $entry = $snapshot->entry;
        if ($usage?->hasUnknownCounters() === true) {
            $usage = null;
        }

        $rateCost = $receipt !== null
            ? $this->rateCardCostMicros($snapshot, $receipt)
            : ($usage === null ? null : self::rateCost($entry, $usage));

        $amount = $receipt->confirmedAmount->providerCostAmount ?? ($rateCost === null
            ? throw new InvalidArgumentException('A confirmed amount or known usage is required.')
            : MeteringMath::scale8FromMicros($rateCost));
        $micros = MeteringMath::microsCeilFromScale8($amount);

        $credits = match ($policy->conversionMode) {
            ConversionMode::ReferenceModelAnchor => self::costCredits(
                $amount,
                $policy->creditScale,
                $policy->referenceCostMicrosPerCredit,
                $policy->marginBps,
            ),
            ConversionMode::CostMultiplier => self::costCredits(
                $amount,
                $policy->creditScale,
                $policy->creditPriceMicros,
                $policy->markupMultiplierBps(),
            ),
            ConversionMode::ExplicitPerModelWeights => $usage === null
                ? ($policy->fallbackCreditPriceMicros === null
                    ? null
                    : self::costCredits(
                        $amount,
                        $policy->creditScale,
                        $policy->fallbackCreditPriceMicros,
                        10_000 + ($policy->fallbackMarkupBps ?? 0),
                    ))
                : self::weighted(
                    $usage,
                    $policy->explicitWeights ?? throw new InvalidArgumentException('Missing weights.'),
                    $entry->thinkingIncludedInOutput,
                ),
        };

        return new DualValuation(
            conversionMode: $policy->conversionMode,
            rateCardSnapshotSha256: $snapshot->snapshotSha256,
            policyId: $policy->policyId,
            policyRevision: $policy->policyRevision,
            usageDigest: $usage->usageDigest ?? '',
            estimated: $estimated,
            providerCostMicros: MeteringMath::assertNumeric38($micros),
            providerCostAmount30_8: $amount,
            providerCurrency: $entry->providerCurrency,
            billableCreditsMinor: $credits === null ? null : MeteringMath::assertNumeric38($credits),
            creditScale: $policy->creditScale,
            reconciliationRequired: $credits === null,
        );
    }

    /**
     * @param  numeric-string  $amount
     * @return numeric-string
     */
    private static function costCredits(string $amount, int $scale, ?int $price, ?int $multiplier): string
    {
        if ($price === null || $multiplier === null) {
            throw new InvalidArgumentException('Missing conversion parameters.');
        }

        $units = bcmul($amount, '100000000', 0);
        $numerator = bcmul(bcmul($units, (string) $multiplier, 0), bcpow('10', (string) $scale, 0), 0);

        return MeteringMath::ceilDiv($numerator, bcmul((string) $price, '1000000', 0));
    }

    private static function providerRates(RateCardEntry $entry): ExplicitModelWeights
    {
        return new ExplicitModelWeights(
            inputPerMillionMinor: $entry->textInputMicrosPerMillion,
            cachedInputPerMillionMinor: $entry->cachedInputRateSpecified ? $entry->cachedInputMicrosPerMillion : $entry->textInputMicrosPerMillion,
            cacheWritePerMillionMinor: $entry->cacheWriteRateSpecified ? $entry->cacheWriteMicrosPerMillion : $entry->textInputMicrosPerMillion,
            outputPerMillionMinor: $entry->textOutputMicrosPerMillion,
            reasoningPerMillionMinor: $entry->reasoningMicrosPerMillion,
            embeddingPerMillionMinor: $entry->embeddingMicrosPerMillion,
            audioInputPerMinuteMinor: $entry->audioInputMicrosPerMinute,
            audioOutputPerMinuteMinor: $entry->audioOutputMicrosPerMinute,
            perImageMinor: $entry->imageInputMicrosPerUnit,
            perOcrPageMinor: $entry->documentPageMicrosPerUnit,
            storagePerTokenHourMinor: $entry->storagePerTokenHourMicros,
            fixedCallMinor: $entry->perRequestSurchargeMicros,
            cacheCreateMinor: $entry->cacheCreateMicros,
        );
    }

    /** @return numeric-string */
    private static function rateCost(RateCardEntry $entry, NormalizedUsage $usage): string
    {
        return $entry->billingMode === BillingMode::MeteredApi
            ? self::weighted($usage, self::providerRates($entry), $entry->thinkingIncludedInOutput)
            : '0';
    }

    /** @return numeric-string */
    private static function weighted(NormalizedUsage $usage, ExplicitModelWeights $weights, bool $joint): string
    {
        $tokens = '0';
        foreach ([
            [$usage->uncachedInputTokens, $weights->inputPerMillionMinor],
            [$usage->cachedInputTokens, $weights->cachedInputPerMillionMinor],
            [$usage->cacheWriteTokens, $weights->cacheWritePerMillionMinor],
            [$usage->outputTokens, $weights->outputPerMillionMinor],
            [$usage->reasoningTokens, $joint ? $weights->outputPerMillionMinor : $weights->reasoningPerMillionMinor],
            [$usage->embeddingTokens, $weights->embeddingPerMillionMinor],
        ] as [$count, $rate]) {
            $tokens = bcadd($tokens, bcmul((string) $count, (string) $rate, 0), 0);
        }

        $total = MeteringMath::ceilDiv($tokens, '1000000');

        foreach ([
            [$usage->audioInputMs, $weights->audioInputPerMinuteMinor],
            [$usage->audioOutputMs, $weights->audioOutputPerMinuteMinor],
        ] as [$ms, $rate]) {
            $total = bcadd($total, MeteringMath::ceilDiv(bcmul((string) $ms, (string) $rate, 0), '60000'), 0);
        }

        foreach ([
            [$usage->imageUnits, $weights->perImageMinor],
            [$usage->ocrPages, $weights->perOcrPageMinor],
            [$usage->cacheStorageTokenHours, $weights->storagePerTokenHourMinor],
        ] as [$count, $rate]) {
            $total = bcadd($total, bcmul((string) $count, (string) $rate, 0), 0);
        }

        return bcadd($total, bcadd((string) $weights->fixedCallMinor, (string) $weights->cacheCreateMinor, 0), 0);
    }
}
