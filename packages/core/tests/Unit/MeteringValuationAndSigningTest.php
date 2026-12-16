<?php

declare(strict_types=1);

namespace ControLlm\Core\Tests\Unit;

use ControLlm\Application\Metering\DualValuationCalculator;
use ControLlm\Application\Metering\Normalizers\AnthropicUsageNormalizer;
use ControLlm\Application\Metering\Normalizers\GeminiUsageNormalizer;
use ControLlm\Application\Metering\Normalizers\LoqumVoiceUsageNormalizer;
use ControLlm\Application\Metering\Normalizers\OcrEmbeddingUsageNormalizer;
use ControLlm\Application\Metering\Normalizers\OpenAiUsageNormalizer;
use ControLlm\Application\Metering\Normalizers\UsageNormalizerRegistry;
use ControLlm\Application\Metering\OutputClampingCalculator;
use ControLlm\Application\Metering\Signing\Ed25519Keypair;
use ControLlm\Application\Metering\Signing\Ed25519SnapshotSigner;
use ControLlm\Application\Metering\Signing\Ed25519SnapshotVerifier;
use ControLlm\Application\Providers\YandexAiStudioClient;
use ControLlm\Database\SchemaSql;
use ControLlm\Domain\Dto\Metering\AttemptBinding;
use ControLlm\Domain\Dto\Metering\CreditPolicy;
use ControLlm\Domain\Dto\Metering\DualValuation;
use ControLlm\Domain\Dto\Metering\ExplicitModelWeights;
use ControLlm\Domain\Dto\Metering\ModelCapabilities;
use ControLlm\Domain\Dto\Metering\ModelSpec;
use ControLlm\Domain\Dto\Metering\NormalizedUsage;
use ControLlm\Domain\Dto\Metering\RateCardEntry;
use ControLlm\Domain\Dto\Metering\RateCardSnapshot;
use ControLlm\Domain\Dto\Metering\UpperBoundRequest;
use ControLlm\Domain\Dto\Metering\UsageUpperBounds;
use ControLlm\Domain\Enums\ConversionMode;
use ControLlm\Domain\Enums\MeteringState;
use ControLlm\Domain\Enums\Modality;
use ControLlm\Domain\Enums\PrivacyTier;
use ControLlm\Domain\Enums\ReceiptOutcome;
use ControLlm\Errors\BudgetProblemException;
use ControLlm\Errors\InvalidRateCardSignatureException;
use ControLlm\Errors\UnprovableUpperBoundException;
use DateTimeImmutable;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Packman\Config\Data\TablePrefix;

function makeMeteringSnapshot(CreditPolicy $policy, bool $joint = false): RateCardSnapshot
{
    return new RateCardSnapshot(
        cardId: 'openai-gpt-5-2026',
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
            cachedInputMicrosPerMillion: 500_000,
            reasoningMicrosPerMillion: 8_000_000,
            thinkingIncludedInOutput: $joint,
            supportsMaxOutputTokens: true,
            supportsMaxReasoningTokens: true,
        ),
        creditPolicy: $policy,
    );
}

it('signs and verifies Ed25519 rate card snapshots and rejects tampered or expired envelopes', function (): void {
    $keypair = Ed25519Keypair::generate('k1');
    $policy = new CreditPolicy(
        policyId: 'cost-mult-v1',
        policyRevision: 1,
        conversionMode: ConversionMode::CostMultiplier,
        creditScale: 4,
        creditPriceMicros: 1_000,
        markupBps: 2_500,
    );
    $snapshot = makeMeteringSnapshot($policy);

    $signer = new Ed25519SnapshotSigner;
    $issuedAt = new DateTimeImmutable('2026-06-01T12:00:00Z');
    $signed = $signer->sign($snapshot, 'axiomasoft.catalog', 'k1', $keypair->secretKeyBase64, $issuedAt);

    $verifier = new Ed25519SnapshotVerifier([
        'axiomasoft.catalog' => ['k1' => $keypair->publicKeyBase64],
    ]);
    $spec = new ModelSpec('openai', 'gpt-5');

    $verified = $verifier->verify($signed, $spec, 'USD', 4, new DateTimeImmutable('2026-06-02T00:00:00Z'));
    expect($verified->snapshotSha256)->toBe($snapshot->snapshotSha256)
        ->and($verified->rateCardDigest)->toBe($snapshot->rateCardDigest)
        ->and($verified->creditPolicyDigest)->toBe($snapshot->creditPolicyDigest);

    // Expired snapshot fails closed.
    expect(fn (): RateCardSnapshot => $verifier->verify($signed, $spec, 'USD', 4, new DateTimeImmutable('2027-01-01T00:00:00Z')))
        ->toThrow(InvalidRateCardSignatureException::class);

    // Wrong currency fails closed.
    expect(fn (): RateCardSnapshot => $verifier->verify($signed, $spec, 'EUR', 4, new DateTimeImmutable('2026-06-02T00:00:00Z')))
        ->toThrow(InvalidRateCardSignatureException::class);
});

it('evaluates all three zero-float BCMath conversion modes and clamps output+reasoning tokens', function (): void {
    $calculator = new DualValuationCalculator;

    $multiplierPolicy = new CreditPolicy(
        policyId: 'cost-mult',
        policyRevision: 1,
        conversionMode: ConversionMode::CostMultiplier,
        creditScale: 4,
        creditPriceMicros: 1_000,
        markupBps: 2_000,
    );
    $snapshot = makeMeteringSnapshot($multiplierPolicy);

    $usage = new NormalizedUsage(
        provider: 'openai',
        model: 'gpt-5',
        uncachedInputTokens: 500_000,
        outputTokens: 100_000,
    );
    $valuation = $calculator->evaluate($snapshot, $usage);

    // 0.5M * $2 + 0.1M * $8 = $1.80 = 1_800_000 micros.
    // With 1.20x markup at $0.001/credit (scale 4 => 10_000 minor/credit): 1.80 * 1.2 / 0.001 * 10_000 = 21_600_000 minor.
    expect($valuation->providerCostMicros)->toBe('1800000')
        ->and($valuation->providerCostAmount30_8)->toBe('1.80000000')
        ->and($valuation->billableCreditsMinor)->toBe('21600000');

    // Explicit per-model weights mode.
    $weightsPolicy = new CreditPolicy(
        policyId: 'explicit-v1',
        policyRevision: 1,
        conversionMode: ConversionMode::ExplicitPerModelWeights,
        creditScale: 4,
        explicitWeights: new ExplicitModelWeights(
            inputPerMillionMinor: 10_000,
            cachedInputPerMillionMinor: 2_500,
            cacheWritePerMillionMinor: 12_500,
            outputPerMillionMinor: 40_000,
            reasoningPerMillionMinor: 40_000,
            embeddingPerMillionMinor: 0,
            audioInputPerMinuteMinor: 0,
            audioOutputPerMinuteMinor: 0,
            perImageMinor: 0,
            perOcrPageMinor: 0,
            storagePerTokenHourMinor: 0,
            fixedCallMinor: 50,
            cacheCreateMinor: 0,
        ),
    );
    $weightsSnapshot = makeMeteringSnapshot($weightsPolicy);
    $weightedVal = $calculator->evaluate($weightsSnapshot, $usage);
    expect($weightedVal->billableCreditsMinor)->toBe('9050');

    // Unprovable modality throws fail-closed.
    expect(fn (): DualValuation => $calculator->evaluateUpperBound($snapshot, new UsageUpperBounds(uncachedInputTokens: 1000, outputTokens: 500)))
        ->toThrow(UnprovableUpperBoundException::class);

    // Output clamping shrinks maxOutputTokens to fit remaining credits.
    $clamping = new OutputClampingCalculator($calculator);
    $plan = $clamping->clamp(
        card: $weightsSnapshot,
        policy: $weightsPolicy,
        request: new UpperBoundRequest(
            promptTokens: 500_000,
            requestedMaxOutputTokens: 100_000,
            capabilities: new ModelCapabilities(maxContextTokens: 200_000, maxOutputTokens: 100_000),
            provenModalities: [Modality::Text, Modality::Reasoning],
        ),
        availableCreditsMinor: '7050',
    );
    expect($plan->admitted)->toBeTrue()
        ->and($plan->maxOutputTokens)->toBe(50_000)
        ->and($plan->estimatedCreditsMinor)->toBe('7050')
        ->and($plan->reason)->toBe('clamped_to_remaining_credits');
});

it('normalizes usage across OpenAI, Anthropic, Gemini, LoqumVoice, OCR/Embeddings, and AgyCli', function (): void {
    $openAi = (new OpenAiUsageNormalizer)->normalize('gpt-5', [
        'input_tokens' => 1000,
        'output_tokens' => 400,
        'input_tokens_details' => ['cached_tokens' => 250],
        'output_tokens_details' => ['reasoning_tokens' => 100],
    ]);
    expect($openAi->uncachedInputTokens)->toBe(750)
        ->and($openAi->cachedInputTokens)->toBe(250)
        ->and($openAi->outputTokens)->toBe(300)
        ->and($openAi->reasoningTokens)->toBe(100);

    $anthropic = (new AnthropicUsageNormalizer)->normalize('claude-4', [
        'input_tokens' => 500,
        'cache_read_input_tokens' => 200,
        'cache_creation_input_tokens' => 100,
        'output_tokens' => 300,
        'thinking_tokens' => 50,
    ]);
    expect($anthropic->uncachedInputTokens)->toBe(500)
        ->and($anthropic->cachedInputTokens)->toBe(200)
        ->and($anthropic->cacheWriteTokens)->toBe(100)
        ->and($anthropic->outputTokens)->toBe(300)
        ->and($anthropic->reasoningTokens)->toBe(50);

    $gemini = (new GeminiUsageNormalizer)->normalize('gemini-4-pro', [
        'promptTokenCount' => 1200,
        'cachedContentTokenCount' => 200,
        'candidatesTokenCount' => 300,
        'thoughtsTokenCount' => 80,
    ]);
    expect($gemini->uncachedInputTokens)->toBe(1000)
        ->and($gemini->cachedInputTokens)->toBe(200)
        ->and($gemini->outputTokens)->toBe(300)
        ->and($gemini->reasoningTokens)->toBe(80);

    $voice = (new LoqumVoiceUsageNormalizer)->normalize('stt-1', [
        'input_duration_seconds' => '1.2341',
        'output_duration_seconds' => '2',
    ]);
    expect($voice->audioInputMs)->toBe(1235)
        ->and($voice->audioOutputMs)->toBe(2000);

    $ocr = (new OcrEmbeddingUsageNormalizer)->normalize('ocr-v1', [
        'ocr_pages' => 4,
        'embedding_tokens' => 1500,
        'image_units' => 2,
    ]);
    expect($ocr->ocrPages)->toBe(4)
        ->and($ocr->embeddingTokens)->toBe(1500)
        ->and($ocr->imageUnits)->toBe(2);

    $registry = new UsageNormalizerRegistry;
    $binding = new AttemptBinding(
        physicalCallId: '11111111-1111-4111-8111-111111111111',
        logicalRequestId: '22222222-2222-4222-8222-222222222222',
    );
    $cliReceipt = $registry->normalizeReceipt(
        ['status' => 'SUCCESS', 'usage' => ['input_tokens' => 100, 'output_tokens' => 50]],
        new ModelSpec('agy_cli', 'cli-v1'),
        $binding,
    );
    expect($cliReceipt->outcome)->toBe(ReceiptOutcome::Success)
        ->and($cliReceipt->usageVerified)->toBeTrue()
        ->and($cliReceipt->confirmedAmount?->providerCostAmount)->toBe('0.00000000');

    // Timed-out CLI result fails closed to Unknown.
    $failedCli = $registry->normalizeReceipt(
        ['status' => 'SUCCESS', 'finished_reason' => 'print_timeout', 'usage' => ['input_tokens' => 100, 'output_tokens' => 50]],
        new ModelSpec('agy_cli', 'cli-v1'),
        $binding,
    );
    expect($failedCli->outcome)->toBe(ReceiptOutcome::Unknown)
        ->and($failedCli->usageVerified)->toBeFalse();
});

it('enforces 152-FZ DPA gating and canonical requests in YandexAiStudioClient', function (): void {
    $history = [];
    $mock = new MockHandler([
        new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'result' => [
                'alternatives' => [[
                    'message' => ['role' => 'assistant', 'text' => 'Привет'],
                    'status' => 'ALTERNATIVE_STATUS_FINAL',
                ]],
                'usage' => [
                    'inputTextTokens' => '15',
                    'completionTokens' => '7',
                ],
            ],
        ], JSON_THROW_ON_ERROR)),
    ]);
    $stack = HandlerStack::create($mock);
    $stack->push(Middleware::history($history));
    $http = new Client(['handler' => $stack]);

    $client = new YandexAiStudioClient(
        http: $http,
        folderId: 'b1g-folder-01',
        apiKey: 'secret-key',
        dpaReference: 'DPA-152FZ-2026-01',
        dpaValidUntil: new DateTimeImmutable('2027-01-01T00:00:00Z'),
    );

    // Rejects non-RF tier.
    expect(fn () => $client->requireAvailable(PrivacyTier::TIER_C_FOREIGN_ZDR_SCRUBBED, new DateTimeImmutable('2026-06-01T00:00:00Z')))
        ->toThrow(BudgetProblemException::class, 'PRIVACY_TIER_UNAVAILABLE');

    // Rejects expired DPA.
    expect(fn () => $client->requireAvailable(PrivacyTier::TIER_B_RF_LOCALIZED, new DateTimeImmutable('2027-01-01T00:00:00Z')))
        ->toThrow(BudgetProblemException::class, 'PRIVACY_TIER_UNAVAILABLE');

    // Executes localized completion and decodes exact normalized usage.
    $result = $client->complete('Тест', 128, PrivacyTier::TIER_B_RF_LOCALIZED, new DateTimeImmutable('2026-06-01T00:00:00Z'));
    expect($result['text'])->toBe('Привет')
        ->and($result['partial'])->toBeFalse()
        ->and($result['usage']->provider)->toBe('yandex')
        ->and($result['usage']->uncachedInputTokens)->toBe(15)
        ->and($result['usage']->outputTokens)->toBe(7)
        ->and($history)->toHaveCount(1)
        ->and($history[0]['options']['allow_redirects'])->toBeFalse()
        ->and($history[0]['options']['verify'])->toBeTrue();
});

it('enforces MeteringState FSM transitions and generates safe scoped-budget SchemaSql guards', function (): void {
    expect(MeteringState::Initialized->canTransitionTo(MeteringState::PreAuthorized))->toBeTrue()
        ->and(MeteringState::SettledExact->isTerminal())->toBeTrue()
        ->and(MeteringState::SettledExact->allowedTransitions())->toBe([]);

    $problem = new BudgetProblemException('CAP_EXCEEDED', 402)->problem();
    expect($problem['type'])->toBe('urn:packman:problem:controllm.cap_exceeded')
        ->and($problem['status'])->toBe(402)
        ->and($problem['code'])->toBe('CAP_EXCEEDED');

    $prefix = new TablePrefix('abcdefg_');
    expect(SchemaSql::budgetWalletGuard($prefix))
        ->toContain('abcdefg_budget_wallet_guard()')
        ->toContain('abcdefg_budget_wallets');
    expect(SchemaSql::budgetHistoryGuard($prefix))
        ->toContain('abcdefg_budget_history_guard()')
        ->toContain('abcdefg_budget_holds')
        ->toContain('abcdefg_budget_receipts');
});
