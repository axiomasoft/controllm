<?php

declare(strict_types=1);

namespace ControLlm\TarifflerBridge\Tests\Unit;

use ControLlm\Domain\Dto\Metering\ClampingPlan;
use ControLlm\Domain\Dto\Metering\CreditPolicy;
use ControLlm\Domain\Dto\Metering\RateCardEntry;
use ControLlm\Domain\Dto\Metering\RateCardSnapshot;
use ControLlm\Domain\Dto\Metering\UpperBoundRequest;
use ControLlm\Domain\Enums\ConversionMode;
use ControLlm\Errors\UnprovableUpperBoundException;
use ControLlm\TarifflerBridge\Meters\AiCreditsMeterDefinition;
use ControLlm\TarifflerBridge\Meters\CommerceUpperBoundsMapper;
use ControLlm\TarifflerBridge\Plugins\ControLlmTarifflerPlugin;
use DateTimeImmutable;
use InvalidArgumentException;
use Tariffler\Quotas\Enums\MeterAggregation;

function makeTarifflerSnapshot(int $creditScale = 4): RateCardSnapshot
{
    return new RateCardSnapshot(
        cardId: 'tariffler-gpt-5',
        issuer: 'axiomasoft.catalog',
        keyId: 'k1',
        validFrom: new DateTimeImmutable('2026-01-01T00:00:00Z'),
        validUntil: new DateTimeImmutable('2027-01-01T00:00:00Z'),
        entry: new RateCardEntry(
            provider: 'openai',
            model: 'gpt-5',
            providerCurrency: 'USD',
            textInputMicrosPerMillion: 2_000_000,
            textOutputMicrosPerMillion: 8_000_000,
        ),
        creditPolicy: new CreditPolicy(
            policyId: 'tariffler-policy',
            policyRevision: 1,
            conversionMode: ConversionMode::CostMultiplier,
            creditScale: $creditScale,
            creditPriceMicros: 1_000,
            markupBps: 0,
        ),
    );
}

/** @return array<string, int> */
function fullWireBounds(int $input = 100_000, int $output = 50_000): array
{
    return [
        'uncached_input_tokens' => $input,
        'cached_input_tokens' => 0,
        'cache_write_tokens' => 0,
        'output_tokens' => $output,
        'reasoning_tokens' => 0,
        'audio_input_ms' => 0,
        'audio_output_ms' => 0,
        'image_units' => 0,
        'embedding_tokens' => 0,
        'ocr_pages' => 0,
        'cache_storage_token_hours' => 0,
    ];
}

it('describes, estimates, and measures AI credits consistently via AiCreditsMeterDefinition', function (): void {
    $meter = new AiCreditsMeterDefinition;
    $snapshot = makeTarifflerSnapshot();
    $params = [
        'rate_card_snapshot_json' => $snapshot->json(includeSignature: false),
        'rate_card_digest' => $snapshot->rateCardDigest,
        'credit_policy_digest' => $snapshot->creditPolicyDigest,
    ];

    $described = $meter->describe();
    expect($meter->id())->toBe('controllm.ai_credits')
        ->and($meter->version())->toBe('1')
        ->and($described['unit'])->toBe('credit')
        ->and($described['scale'])->toBe(4)
        ->and($described['aggregation'])->toBe(MeterAggregation::Additive);

    // 0.1M * $2 + 0.05M * $8 = $0.60 => $0.60 / $0.001 * 10_000 = 6_000_000 minor credits.
    expect($meter->estimate(fullWireBounds(100_000, 50_000), $params))->toBe('6000000')
        ->and($meter->measure(['uncached_input_tokens' => 100_000, 'output_tokens' => 50_000], $params))->toBe('6000000');

    // Rejects wrong digest.
    expect(fn (): string => $meter->measure(['uncached_input_tokens' => 1], [...$params, 'rate_card_digest' => str_repeat('0', 64)]))
        ->toThrow(InvalidArgumentException::class, 'Rate card digest mismatch.');

    // Rejects mismatched credit scale.
    $wrongScale = makeTarifflerSnapshot(creditScale: 6);
    expect(fn (): string => $meter->measure(['uncached_input_tokens' => 1], [
        'rate_card_snapshot_json' => $wrongScale->json(includeSignature: false),
        'rate_card_digest' => $wrongScale->rateCardDigest,
        'credit_policy_digest' => $wrongScale->creditPolicyDigest,
    ]))->toThrow(InvalidArgumentException::class, 'creditScale mismatch');
});

it('maps wire upper bounds bidirectionally and rejects denied clamping plans', function (): void {
    $request = CommerceUpperBoundsMapper::fromWire(fullWireBounds(10_000, 4_000));
    $clamped = new ClampingPlan(admitted: true, maxOutputTokens: 2_000, maxReasoningTokens: 500, estimatedCreditsMinor: '100');

    $wire = CommerceUpperBoundsMapper::toWire($request, $clamped);
    expect($wire['uncached_input_tokens'])->toBe(10_000)
        ->and($wire['output_tokens'])->toBe(2_000)
        ->and($wire['reasoning_tokens'])->toBe(500);

    expect(fn (): array => CommerceUpperBoundsMapper::toWire(new UpperBoundRequest(promptTokens: 10), new ClampingPlan(admitted: false)))
        ->toThrow(UnprovableUpperBoundException::class);

    $plugin = new ControLlmTarifflerPlugin;
    expect($plugin->manifest()->id)->toBe('axiomasoft.controllm-tariffler')
        ->and($plugin->manifest()->requires)->toBe(['axiomasoft.controllm', 'tariffler.quotas']);
});
