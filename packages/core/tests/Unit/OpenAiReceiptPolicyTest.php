<?php

declare(strict_types=1);

namespace ControLlm\Core\Tests\Unit;

use ControLlm\Application\Providers\OpenAiReceiptPolicy;
use ControLlm\Domain\Dto\Cache\FileAssetKey;
use ControLlm\Domain\Dto\Requests\AuthorizedProviderOperation;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\PricingSnapshot;
use ControLlm\Domain\Dto\Requests\ProviderCall;
use ControLlm\Domain\Dto\Requests\ProviderUsage;
use ControLlm\Domain\Dto\Requests\VerifiedReceipt;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Domain\Enums\ReceiptOutcome;

it('preserves Retry-After only on transient 429 responses', function (int $status, string $code, ReceiptOutcome $outcome, ?int $wait): void {
    $assessment = (new OpenAiReceiptPolicy)->assessWithHeaders(
        OperationPurpose::Generate,
        $status,
        json_encode(['error' => ['code' => $code]], JSON_THROW_ON_ERROR),
        ['Retry-After' => ['45']],
    );

    expect($assessment->outcome)->toBe($outcome)
        ->and($assessment->cost)->toBe('0.00000000')
        ->and($assessment->usage?->unknown)->toBeFalse()
        ->and($assessment->retryAfterSeconds)->toBe($wait);
})->with([
    [429, 'rate_limit_exceeded', ReceiptOutcome::NonbillableRetry, 45],
    [429, 'project_spend_limit_exceeded', ReceiptOutcome::BilledError, null],
    [429, 'credit_balance_exhausted', ReceiptOutcome::BilledError, null],
    [402, 'payment_required', ReceiptOutcome::BilledError, null],
]);

it('does not convert an ambiguous gateway response into a free retry', function (): void {
    $receipt = (new OpenAiReceiptPolicy)->assess(OperationPurpose::Generate, 504, 'Gateway Timeout');
    expect($receipt->outcome)->toBe(ReceiptOutcome::Unknown)
        ->and($receipt->cost)->toBeNull()
        ->and($receipt->usage?->unknown)->toBeTrue();
});

it('settles valid input counts at zero without charging the reservation', function (): void {
    $receipt = (new OpenAiReceiptPolicy)->assess(OperationPurpose::InputTokenCount, 200, '{"object":"response.input_tokens","input_tokens":4250}');
    expect($receipt->outcome)->toBe(ReceiptOutcome::Success)
        ->and($receipt->cost)->toBe('0.00000000')
        ->and($receipt->usage)->toEqual(new ProviderUsage(0, 0, 0, 0, 0, false))
        ->and($receipt->policyEvidence)->toBe('openai/2:input_token_count');
});

it('keeps invalid input count receipts unsettled', function (string $body): void {
    $receipt = (new OpenAiReceiptPolicy)->assess(OperationPurpose::InputTokenCount, 200, $body);
    expect($receipt->outcome)->toBe(ReceiptOutcome::Unknown)
        ->and($receipt->cost)->toBeNull();
})->with(['{}', '{"input_tokens":-1}', '{"input_tokens":"42"}', '{"object":"response","input_tokens":42}']);

it('bills Chat Completions reasoning exactly once', function (): void {
    $receipt = (new OpenAiReceiptPolicy)->assess(OperationPurpose::Generate, 200, json_encode([
        'choices' => [['finish_reason' => 'stop']],
        'usage' => [
            'prompt_tokens' => 1000, 'prompt_tokens_details' => ['cached_tokens' => 200],
            'completion_tokens' => 500, 'completion_tokens_details' => ['reasoning_tokens' => 100],
        ],
    ], JSON_THROW_ON_ERROR));
    $pricing = new PricingSnapshot('USD', 'fixture/1', OperationPurpose::Generate, 1000, 500, 100, true, 400_000, 1_600_000, 1_600_000, 0, 0, 0, 0, 'fixture', '2099-12-31T23:59:59Z', 100_000);

    expect($receipt->usage)->toEqual(new ProviderUsage(800, 200, 400, 100, 0, false))
        ->and(ProviderUsage::schemaVersionForJson($receipt->usage->json()))->toBe(1)
        ->and($pricing->calculateActualCost($receipt->usage))->toBe('0.00114000');
});

it('separates cache reads, cache writes and reasoning in Responses usage', function (array $writes): void {
    $receipt = (new OpenAiReceiptPolicy)->assess(OperationPurpose::Generate, 200, json_encode([
        'object' => 'response', 'status' => 'completed',
        'usage' => [
            'input_tokens' => 1000, 'input_tokens_details' => ['cached_tokens' => 200, ...$writes],
            'output_tokens' => 450, 'output_tokens_details' => ['reasoning_tokens' => 150],
        ],
    ], JSON_THROW_ON_ERROR));
    expect($receipt->outcome)->toBe(ReceiptOutcome::Success)
        ->and($receipt->finishReason)->toBe('STOP')
        ->and($receipt->usage)->toEqual(new ProviderUsage(400, 200, 300, 150, 0, false, 300, 100))
        ->and(ProviderUsage::schemaVersionForJson($receipt->usage->json()))->toBe(2);
})->with([
    [['cache_write_tokens' => ['ttl_30m_tokens' => 300, 'ttl_12h_tokens' => 100]]],
    [['cache_write_tokens' => 400, 'cache_write_tokens_details' => ['ttl_30m_tokens' => 300, 'ttl_12h_tokens' => 100]]],
]);

it('refuses inconsistent token totals instead of guessing a charge', function (array $details): void {
    $receipt = (new OpenAiReceiptPolicy)->assess(OperationPurpose::Generate, 200, json_encode([
        'usage' => ['input_tokens' => 100, 'output_tokens' => 10, ...$details],
    ], JSON_THROW_ON_ERROR));
    expect($receipt->outcome)->toBe(ReceiptOutcome::Unknown)
        ->and($receipt->cost)->toBeNull();
})->with([
    [['input_tokens_details' => ['cached_tokens' => 99, 'cache_write_tokens' => ['ttl_30m_tokens' => 2]]]],
    [['input_tokens_details' => ['cache_write_tokens' => 8, 'cache_write_tokens_details' => ['ttl_30m_tokens' => 2, 'ttl_12h_tokens' => 7]]]],
    [['output_tokens_details' => ['reasoning_tokens' => 11]]],
    [['output_tokens_details' => ['reasoning_tokens' => -1]]],
]);

it('distinguishes incomplete and refused output from a completed generation', function (string $body, string $reason): void {
    $receipt = (new OpenAiReceiptPolicy)->assess(OperationPurpose::Generate, 200, $body);
    expect($receipt->finishReason)->toBe($reason)
        ->and($receipt->cost)->toBeNull();
})->with([
    ['{"object":"response","status":"incomplete","incomplete_details":{"reason":"max_output_tokens"}}', 'MAX_TOKENS'],
    ['{"object":"response","status":"completed","output":[{"type":"message","content":[{"type":"refusal"}]}]}', 'REFUSAL'],
    ['{"choices":[{"finish_reason":"content_filter"}]}', 'SAFETY'],
]);

it('settles permanent rejections without charging or retrying', function (int $status): void {
    $receipt = (new OpenAiReceiptPolicy)->assessWithHeaders(OperationPurpose::Generate, $status, '{"error":{"message":"Rejected"}}', ['Retry-After' => '30']);

    expect($receipt->outcome)->toBe(ReceiptOutcome::BilledError)
        ->and($receipt->policyEvidence)->toBe("openai/1:http_{$status}_client_rejected")
        ->and($receipt->cost)->toBe('0.00000000')
        ->and($receipt->usage?->unknown)->toBeFalse()
        ->and($receipt->retryAfterSeconds)->toBeNull();
})->with([400, 401, 403, 404, 422]);

it('preserves the service unavailable retry window', function (): void {
    $receipt = (new OpenAiReceiptPolicy)->assessWithHeaders(OperationPurpose::Generate, 503, 'Service Unavailable', ['Retry-After' => '45']);

    expect($receipt->outcome)->toBe(ReceiptOutcome::NonbillableRetry)
        ->and($receipt->cost)->toBe('0.00000000')
        ->and($receipt->usage?->unknown)->toBeFalse()
        ->and($receipt->retryAfterSeconds)->toBe(45);
});

it('keeps usage unknown on a malformed successful response', function (): void {
    $receipt = (new OpenAiReceiptPolicy)->assess(OperationPurpose::Generate, 200, '{"choices":[');

    expect($receipt->outcome)->toBe(ReceiptOutcome::Unknown)
        ->and($receipt->cost)->toBeNull()
        ->and($receipt->usage?->unknown)->toBeTrue();
});

it('settles confirmed file operations at zero cost', function (OperationPurpose $purpose, string $body, string $evidence): void {
    $receipt = (new OpenAiReceiptPolicy)->assess($purpose, 200, $body);

    expect($receipt->outcome)->toBe(ReceiptOutcome::Success)
        ->and($receipt->cost)->toBe('0.00000000')
        ->and($receipt->usage?->unknown)->toBeFalse()
        ->and($receipt->policyEvidence)->toBe($evidence);
})->with([
    [OperationPurpose::FileUpload, '{"object":"file","id":"file-abc","status":"processed"}', 'openai/2:file_uploaded'],
    [OperationPurpose::Delete, '{"object":"file","id":"file-abc","deleted":true}', 'openai/2:file_deleted'],
]);

it('requires a valid file id and explicit proof of deletion', function (OperationPurpose $purpose, string $body): void {
    $receipt = (new OpenAiReceiptPolicy)->assess($purpose, 200, $body);

    expect($receipt->outcome)->toBe(ReceiptOutcome::Unknown)
        ->and($receipt->cost)->toBeNull();
})->with([
    [OperationPurpose::FileUpload, '{}'],
    [OperationPurpose::FileUpload, '{"id":"file-abc","deleted":true}'],
    [OperationPurpose::Delete, '{"id":"file-abc"}'],
    [OperationPurpose::Delete, '{"id":"file-abc","deleted":false}'],
    [OperationPurpose::Delete, '{"id":"other","deleted":true}'],
]);

it('never revives a deleted file from stale processed status', function (): void {
    $policy = new OpenAiReceiptPolicy;
    $body = '{"id":"file-abc","object":"file","deleted":true,"status":"processed"}';
    $assessment = $policy->assess(OperationPurpose::Delete, 200, $body);
    $hash = hash('sha256', $body);
    $context = new PinnedLlmContext('openai', 'account', 'v1', 'test-model', 'catalog/1', [], []);
    $key = new FileAssetKey($context, hash('sha256', 'pdf'), 'application/pdf');
    $call = new ProviderCall(
        new AuthorizedProviderOperation('logical', 'physical', 1, 'token', 'owner', 1, 'reservation'),
        OperationPurpose::Delete, str_repeat('a', 64), $key->hash, $context, 'USD', 'period', '0.00000000',
        'completed', true, 'receipt', 'local', 'r.json', $hash, 'success', $assessment,
    );
    $asset = $policy->assetMetadata($key, new VerifiedReceipt($call, $hash, 200, $body, $assessment));

    expect($asset->uri)->toBe('openai://files/file-abc')
        ->and($asset->state)->toBe('FAILED')
        ->and($asset->usable())->toBeFalse();
});

it('recognizes HTTP dates for a temporary outage and ignores them for permanent quota errors', function (): void {
    $policy = new OpenAiReceiptPolicy;
    $now = 1800000000;
    $headers = ['rEtRy-aFtEr' => [gmdate('D, d M Y H:i:s', $now + 90).' GMT']];
    expect($policy->classifyHttpError(503, '', $headers, $now)->retryAfterSeconds)->toBe(90)
        ->and($policy->classifyHttpError(429, '{"error":{"type":"credit_balance_exhausted"}}', $headers, $now)->retryAfterSeconds)->toBeNull();
});
