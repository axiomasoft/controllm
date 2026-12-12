<?php

declare(strict_types=1);

namespace ControLlm\Core\Tests\Unit;

use ControLlm\Application\Providers\GeminiAssetReceiptPolicy;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Domain\Enums\ProviderErrorCode;
use ControLlm\Domain\Enums\ProviderErrorKind;
use ControLlm\Domain\Enums\ReceiptOutcome;

/** @param  array<string, mixed>  $value */
function geminiJson(array $value): string
{
    return json_encode($value, JSON_THROW_ON_ERROR);
}

it('classifies Gemini HTTP errors for routing decisions', function (): void {
    $policy = new GeminiAssetReceiptPolicy;
    $now = 1_800_000_000;
    $daily = geminiJson(['error' => ['code' => 429, 'status' => 'RESOURCE_EXHAUSTED', 'details' => [
        ['@type' => 'type.googleapis.com/google.rpc.QuotaFailure', 'violations' => [['quotaId' => 'GenerateRequestsPerDayPerProjectPerModel']]],
    ]]]);
    $zero = geminiJson(['error' => ['code' => 429, 'details' => [['violations' => [['quotaValue' => '0']]]]]]);
    $processing = geminiJson(['error' => ['code' => 400, 'status' => 'FAILED_PRECONDITION', 'message' => 'File abc is not in an ACTIVE state']]);

    $prepay = $policy->classifyHttpError(402, '');
    expect($prepay->kind)->toBe(ProviderErrorKind::BalanceExhausted)
        ->and($prepay->pauseBillingGroup)->toBeTrue()
        ->and($prepay->errorCode)->toBe(ProviderErrorCode::GeminiPrepayBalanceExhausted)
        ->and($policy->classifyHttpError(429, $daily)->kind)->toBe(ProviderErrorKind::DailyQuotaExhausted)
        ->and($policy->classifyHttpError(429, $daily)->providerCode)->toBe('GenerateRequestsPerDayPerProjectPerModel')
        ->and($policy->classifyHttpError(429, $zero)->providerCode)->toBe('quota_limit_zero');

    $transient = $policy->classifyHttpError(429, '{"error":{"status":"RESOURCE_EXHAUSTED"}}', ['Retry-After' => '7'], $now);
    expect($transient->kind)->toBe(ProviderErrorKind::TransientRateLimit)
        ->and($transient->retryAfterSeconds)->toBe(7)
        ->and($transient->shouldFailFast)->toBeFalse()
        ->and($policy->classifyHttpError(503, 'not json', ['retry-after' => '3'], $now)->kind)->toBe(ProviderErrorKind::ServiceUnavailable)
        ->and($policy->classifyHttpError(503, 'not json', ['retry-after' => '3'], $now)->retryAfterSeconds)->toBe(3)
        ->and($policy->classifyHttpError(401, '')->kind)->toBe(ProviderErrorKind::AuthExpired)
        ->and($policy->classifyHttpError(403, '')->shouldFailFast)->toBeTrue()
        ->and($policy->classifyHttpError(400, $processing)->kind)->toBe(ProviderErrorKind::FileProcessing)
        ->and($policy->classifyHttpError(400, $processing)->retryAfterSeconds)->toBe(3)
        ->and($policy->classifyHttpError(404, '{"error":{"status":"NOT_FOUND"}}')->kind)->toBe(ProviderErrorKind::ClientRejected)
        ->and($policy->classifyHttpError(500, '')->kind)->toBe(ProviderErrorKind::Unknown);
});

it('settles prepay, quota and retryable statuses without inventing charges', function (): void {
    $policy = new GeminiAssetReceiptPolicy;
    $daily = geminiJson(['error' => ['code' => 429, 'details' => [['violations' => [['quotaId' => 'RequestsPerDay']]]]]]);

    $prepay = $policy->assess(OperationPurpose::Generate, 402, '');
    expect($prepay->outcome)->toBe(ReceiptOutcome::BilledError)
        ->and($prepay->cost)->not->toBeNull()
        ->and(bccomp((string) $prepay->cost, '0', 8))->toBe(0)
        ->and($prepay->policyEvidence)->toBe(GeminiAssetReceiptPolicy::PREPAY_402_POLICY_EVIDENCE)
        ->and($policy->assess(OperationPurpose::Generate, 429, $daily)->policyEvidence)->toBe('gemini-assets/2:http_429_daily_quota_exhausted')
        ->and($policy->assess(OperationPurpose::Generate, 429, '{}', ['Retry-After' => '5'])->outcome)->toBe(ReceiptOutcome::NonbillableRetry)
        ->and($policy->assess(OperationPurpose::Generate, 503, '')->outcome)->toBe(ReceiptOutcome::NonbillableRetry)
        ->and($policy->assess(OperationPurpose::Lookup, 404, '')->outcome)->toBe(ReceiptOutcome::NonbillableRetry)
        ->and($policy->assessWithHeaders(OperationPurpose::Generate, 429, '{}', ['Retry-After' => '5'])->retryAfterSeconds)->toBe(5);
});

it('keeps unproven charges unknown instead of guessing', function (int $status, string $body, OperationPurpose $purpose): void {
    $assessment = new GeminiAssetReceiptPolicy()->assess($purpose, $status, $body);

    expect($assessment->outcome)->toBe(ReceiptOutcome::Unknown)
        ->and($assessment->cost)->toBeNull()
        ->and($assessment->usage?->unknown)->toBeTrue();
})->with([
    'gateway error' => [502, '{"candidates":[]}', OperationPurpose::Generate],
    'malformed json' => [200, '{', OperationPurpose::Generate],
    'storage purpose' => [200, '{}', OperationPurpose::CacheStorage],
    'error body on 200' => [200, '{"error":{"code":500}}', OperationPurpose::Generate],
    'no candidates' => [200, '{"usageMetadata":{"promptTokenCount":1}}', OperationPurpose::Generate],
    'banned reported model' => [200, '{"candidates":[{"finishReason":"STOP"}],"modelVersion":"models/gemini-4-argon","usageMetadata":{"promptTokenCount":1,"candidatesTokenCount":1}}', OperationPurpose::Generate],
    'negative usage' => [200, '{"candidates":[{"finishReason":"STOP"}],"usageMetadata":{"promptTokenCount":-1,"candidatesTokenCount":1}}', OperationPurpose::Generate],
    'cached above prompt' => [200, '{"candidates":[{"finishReason":"STOP"}],"usageMetadata":{"promptTokenCount":1,"cachedContentTokenCount":5,"candidatesTokenCount":1}}', OperationPurpose::Generate],
    'mismatched error code' => [400, '{"error":{"code":401}}', OperationPurpose::Generate],
    'upload without file' => [200, '{"name":"files/a"}', OperationPurpose::FileUpload],
    'cache create returning a file' => [200, '{"name":"files/a","uri":"u","expirationTime":"t","state":"ACTIVE"}', OperationPurpose::CacheCreate],
    'interactions in progress' => [200, '{"status":"in_progress","outputs":[]}', OperationPurpose::Generate],
]);

it('measures generateContent usage, including blocked and zero-output answers', function (): void {
    $policy = new GeminiAssetReceiptPolicy;
    $reported = $policy->assess(OperationPurpose::Generate, 200, geminiJson([
        'candidates' => [['finishReason' => 'STOP']],
        'modelVersion' => 'gemini-3-pro-001',
        'usageMetadata' => ['promptTokenCount' => 100, 'toolUsePromptTokenCount' => 10, 'cachedContentTokenCount' => 40, 'candidatesTokenCount' => 20, 'thoughtsTokenCount' => 5, 'totalTokenCount' => 135],
    ]));

    expect($reported->outcome)->toBe(ReceiptOutcome::Success)
        ->and($reported->policyEvidence)->toBe('gemini-assets/2:generation_reported_usage')
        ->and($reported->resolvedModelVersion)->toBe('gemini-3-pro-001')
        ->and($reported->finishReason)->toBe('STOP')
        ->and($reported->usage?->uncachedInput)->toBe(70)
        ->and($reported->usage?->cachedInput)->toBe(40)
        ->and($reported->usage?->output)->toBe(20)
        ->and($reported->usage?->thinking)->toBe(5);

    $blocked = $policy->assess(OperationPurpose::Generate, 200, geminiJson([
        'promptFeedback' => ['blockReason' => 'SAFETY'],
        'usageMetadata' => ['promptTokenCount' => 12],
    ]));
    $truncatedTotal = $policy->assess(OperationPurpose::Generate, 200, geminiJson([
        'candidates' => [['finishReason' => 'STOP']],
        'usageMetadata' => ['promptTokenCount' => 12, 'thoughtsTokenCount' => 3, 'totalTokenCount' => 15],
    ]));
    $missingOutput = $policy->assess(OperationPurpose::Generate, 200, geminiJson([
        'candidates' => [['finishReason' => 'STOP']],
        'usageMetadata' => ['promptTokenCount' => 12],
    ]));
    $noUsage = $policy->assess(OperationPurpose::Generate, 200, '{"candidates":[{"finishReason":"MAX_TOKENS"}]}');

    expect($blocked->finishReason)->toBe('SAFETY')
        ->and($blocked->usage?->output)->toBe(0)
        ->and($truncatedTotal->usage?->output)->toBe(0)
        ->and($missingOutput->outcome)->toBe(ReceiptOutcome::Unknown)
        ->and($noUsage->outcome)->toBe(ReceiptOutcome::Success)
        ->and($noUsage->usage?->unknown)->toBeTrue()
        ->and($noUsage->policyEvidence)->toBe('gemini-assets/2:generation_unknown_usage_conservative_bound');
});

it('measures Interactions usage and finish reasons', function (): void {
    $policy = new GeminiAssetReceiptPolicy;
    $done = $policy->assess(OperationPurpose::Generate, 200, geminiJson([
        'status' => 'completed',
        'model' => 'gemini-4-pro',
        'outputs' => [],
        'usage' => ['total_input_tokens' => 50, 'total_cached_tokens' => 20, 'total_output_tokens' => 10, 'total_thought_tokens' => 4, 'total_tokens' => 64],
    ]));
    $incomplete = $policy->assess(OperationPurpose::Generate, 200, '{"status":"incomplete","incomplete_details":{"reason":"max_output_tokens"},"outputs":[]}');

    expect($done->policyEvidence)->toBe('gemini-assets/2:interactions_reported_usage')
        ->and($done->finishReason)->toBe('STOP')
        ->and($done->usage?->uncachedInput)->toBe(30)
        ->and($done->usage?->cachedInput)->toBe(20)
        ->and($done->usage?->thinking)->toBe(4)
        ->and($incomplete->finishReason)->toBe('MAX_TOKENS')
        ->and($incomplete->usage?->unknown)->toBeTrue()
        ->and($policy->assess(OperationPurpose::Generate, 200, '{"status":"completed","outputs":[],"usage":{"total_input_tokens":1,"total_cached_tokens":2,"total_output_tokens":0}}')->outcome)
        ->toBe(ReceiptOutcome::Unknown);
});

it('settles provider rejections as zero-cost billed errors and cache misses as nonbillable', function (): void {
    $policy = new GeminiAssetReceiptPolicy;
    $rejected = $policy->assess(OperationPurpose::Generate, 400, '{"error":{"code":400,"message":"bad schema"},"modelVersion":"gemini-3-pro"}');
    $billed = $policy->assess(OperationPurpose::Generate, 400, geminiJson([
        'error' => ['code' => 400],
        'usageMetadata' => ['promptTokenCount' => 9, 'candidatesTokenCount' => 0],
    ]));
    $cacheMiss = $policy->assess(OperationPurpose::Generate, 404, '{"error":{"code":404,"message":"CachedContent not found (or permission denied)"}}');
    $cacheGone = $policy->assess(OperationPurpose::Generate, 404, '{"error":{"code":404,"message":"cachedContents/abc-1 does not exist"}}');

    expect($rejected->outcome)->toBe(ReceiptOutcome::BilledError)
        ->and(bccomp((string) $rejected->cost, '0', 8))->toBe(0)
        ->and($rejected->resolvedModelVersion)->toBe('gemini-3-pro')
        ->and($billed->outcome)->toBe(ReceiptOutcome::BilledError)
        ->and($billed->cost)->toBeNull()
        ->and($billed->usage?->uncachedInput)->toBe(9)
        ->and($cacheMiss->outcome)->toBe(ReceiptOutcome::NonbillableCacheMiss)
        ->and($cacheGone->outcome)->toBe(ReceiptOutcome::NonbillableCacheMiss);
});

it('accounts uploaded files and created caches by their reported metadata', function (): void {
    $policy = new GeminiAssetReceiptPolicy;
    $upload = $policy->assess(OperationPurpose::FileUpload, 200, geminiJson(['file' => [
        'name' => 'files/abc-1', 'uri' => 'https://generativelanguage.googleapis.com/v1beta/files/abc-1', 'state' => 'PROCESSING', 'expirationTime' => '2099-01-01T00:00:00Z',
    ]]));
    $cache = $policy->assess(OperationPurpose::CacheCreate, 200, geminiJson([
        'name' => 'cachedContents/c1', 'model' => 'models/gemini-3-pro', 'createTime' => '2026-01-01T00:00:00Z', 'expireTime' => '2026-01-01T01:30:00Z',
        'usageMetadata' => ['totalTokenCount' => 1000],
    ]));
    $cacheWithoutUsage = $policy->assess(OperationPurpose::CacheRefresh, 200, '{"name":"cachedContents/c1","model":"models/gemini-3-pro","expireTime":"2026-01-01T01:30:00Z"}');

    expect($upload->outcome)->toBe(ReceiptOutcome::Success)
        ->and($upload->policyEvidence)->toBe('gemini-assets/2:asset_reported_usage')
        ->and($cache->usage?->cacheStorageTokenHours)->toBe(1500)
        ->and($cache->usage?->unknown)->toBeFalse()
        ->and($cacheWithoutUsage->usage?->unknown)->toBeTrue()
        ->and($cacheWithoutUsage->policyEvidence)->toBe('gemini-assets/2:asset_unknown_usage_conservative_bound');
});
