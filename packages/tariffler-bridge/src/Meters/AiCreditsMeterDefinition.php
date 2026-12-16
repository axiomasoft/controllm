<?php

declare(strict_types=1);

namespace ControLlm\TarifflerBridge\Meters;

use ControLlm\Application\Metering\DualValuationCalculator;
use ControLlm\Application\Metering\MeteringMath;
use ControLlm\Domain\Dto\Metering\NormalizedUsage;
use ControLlm\Domain\Dto\Metering\RateCardSnapshot;
use ControLlm\Domain\Dto\Metering\UsageUpperBounds;
use InvalidArgumentException;
use JsonException;
use Override;
use Packman\Attributes\Api;
use Tariffler\Quotas\Contracts\MeterDefinition;
use Tariffler\Quotas\Enums\MeterAggregation;

/**
 * Tariffler quota meter computing AI credit reservations and settled quantities from signed rate cards.
 */
#[Api(since: '1.3')]
final readonly class AiCreditsMeterDefinition implements MeterDefinition
{
    public function __construct(
        private DualValuationCalculator $calculator = new DualValuationCalculator,
    ) {}

    #[Override]
    public function id(): string
    {
        return 'controllm.ai_credits';
    }

    #[Override]
    public function version(): string
    {
        return '1';
    }

    /** @return array{unit: string, scale: int, aggregation: MeterAggregation, dimension_schema: array<string, mixed>} */
    #[Override]
    public function describe(): array
    {
        $dimensions = CommerceUpperBoundsMapper::dimensions();

        return [
            'unit' => 'credit',
            'scale' => 4,
            'aggregation' => MeterAggregation::Additive,
            'dimension_schema' => [
                'upper_bounds' => [
                    'type' => 'object',
                    'properties' => array_fill_keys($dimensions, [
                        'type' => 'integer',
                        'minimum' => 0,
                        'maximum' => MeteringMath::MAX_COUNTER,
                    ]),
                    'required' => $dimensions,
                    'additionalProperties' => false,
                ],
                'credit_policy_digest' => ['type' => 'string', 'pattern' => '^[0-9a-f]{64}$'],
                'rate_card_digest' => ['type' => 'string', 'pattern' => '^[0-9a-f]{64}$'],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $fact
     *
     * @phpstan-assert array<string, int|numeric-string> $fact
     */
    #[Override]
    public function validate(array $fact): void
    {
        CommerceUpperBoundsMapper::validateCounters($fact);
    }

    /**
     * @param  array<string, mixed>  $upperBounds
     * @param  array<string, mixed>  $params
     * @return numeric-string
     */
    #[Override]
    public function estimate(array $upperBounds, array $params): string
    {
        $snapshot = $this->snapshot($params);
        $overhead = $params['input_tokenizer_overhead_bps'] ?? 10_000;
        if (! is_int($overhead) || $overhead < 10_000 || $overhead > 15_000) {
            throw new InvalidArgumentException('Invalid input tokenizer overhead in basis points.');
        }

        $request = CommerceUpperBoundsMapper::fromWire($upperBounds, $overhead);
        $scaleInput = static fn (int $tokens): int => MeteringMath::toInt64Checked(
            MeteringMath::ceilDiv(bcmul((string) $tokens, (string) $request->inputTokenizerOverheadBps, 0), '10000'),
        );

        $bounds = new UsageUpperBounds(
            uncachedInputTokens: $scaleInput($request->inputTokensUpper),
            cachedInputTokens: $scaleInput($request->cachedInputTokensUpper),
            cacheWriteTokens: $scaleInput($request->cacheWriteTokensUpper),
            outputTokens: $request->requestedMaxOutputTokens ?? throw new InvalidArgumentException('Missing output token bound.'),
            reasoningTokens: $request->requestedMaxReasoningTokens,
            audioInputMs: $request->audioInputMsUpper,
            audioOutputMs: $request->audioOutputMsUpper,
            imageUnits: $request->imageUnitsUpper,
            embeddingTokens: $request->embeddingTokensUpper,
            ocrPages: $request->ocrPagesUpper,
            cacheStorageTokenHours: $request->cacheStorageTokenHoursUpper,
            provenModalities: $request->provenModalities,
        );

        $valuation = $this->calculator->evaluateUpperBound($snapshot, $bounds);
        $this->calculator->assertPreFlightBounds($valuation);

        return $valuation->billableCreditsMinor
            ?? throw new InvalidArgumentException('Missing AI credit upper-bound valuation.');
    }

    /**
     * @param  array<string, mixed>  $confirmedBreakdown
     * @param  array<string, mixed>  $params
     * @return numeric-string
     */
    #[Override]
    public function measure(array $confirmedBreakdown, array $params): string
    {
        $this->validate($confirmedBreakdown);
        $snapshot = $this->snapshot($params);

        $usage = new NormalizedUsage(
            uncachedInputTokens: (int) ($confirmedBreakdown['uncached_input_tokens'] ?? 0),
            cachedInputTokens: (int) ($confirmedBreakdown['cached_input_tokens'] ?? 0),
            cacheWriteTokens: (int) ($confirmedBreakdown['cache_write_tokens'] ?? 0),
            outputTokens: (int) ($confirmedBreakdown['output_tokens'] ?? 0),
            reasoningTokens: (int) ($confirmedBreakdown['reasoning_tokens'] ?? 0),
            audioInputMs: (int) ($confirmedBreakdown['audio_input_ms'] ?? 0),
            audioOutputMs: (int) ($confirmedBreakdown['audio_output_ms'] ?? 0),
            imageUnits: (int) ($confirmedBreakdown['image_units'] ?? 0),
            embeddingTokens: (int) ($confirmedBreakdown['embedding_tokens'] ?? 0),
            ocrPages: (int) ($confirmedBreakdown['ocr_pages'] ?? 0),
            cacheStorageTokenHours: (int) ($confirmedBreakdown['cache_storage_token_hours'] ?? 0),
        );

        return $this->calculator->evaluate($snapshot, $usage)->billableCreditsMinor
            ?? throw new InvalidArgumentException('Missing measured AI credit valuation.');
    }

    /** @param array<string, mixed> $params */
    private function snapshot(array $params): RateCardSnapshot
    {
        $json = $params['rate_card_snapshot_json'] ?? null;
        if (! is_string($json)) {
            throw new InvalidArgumentException('Missing rate card snapshot JSON.');
        }

        try {
            $snapshot = RateCardSnapshot::restore($json);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Invalid rate card snapshot JSON.', previous: $exception);
        }

        $rateDigest = $params['rate_card_digest'] ?? null;
        if (! is_string($rateDigest) || $snapshot->rateCardDigest !== $rateDigest) {
            throw new InvalidArgumentException('Rate card digest mismatch.');
        }

        $policyDigest = $params['credit_policy_digest'] ?? null;
        if (! is_string($policyDigest) || $snapshot->creditPolicyDigest !== $policyDigest) {
            throw new InvalidArgumentException('Credit policy digest mismatch.');
        }

        if ($snapshot->creditPolicy->creditScale !== $this->describe()['scale']) {
            throw new InvalidArgumentException('Rate card CreditPolicy creditScale mismatch.');
        }

        return $snapshot;
    }
}
