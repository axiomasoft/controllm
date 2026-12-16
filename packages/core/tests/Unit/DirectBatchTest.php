<?php

declare(strict_types=1);

namespace ControLlm\Core\Tests\Unit;

use ControLlm\Application\Execution\ProviderOperationPlan;
use ControLlm\Application\Execution\ProviderWireRequest;
use ControLlm\Application\Providers\DirectBatch;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\PricingSnapshot;
use ControLlm\Domain\Dto\Requests\RequestIdentity;
use ControLlm\Domain\Enums\AuthHeaderScheme;
use ControLlm\Domain\Enums\OperationPurpose;
use InvalidArgumentException;

function batchTestPlan(string $provider, string $input, OperationPurpose $purpose = OperationPurpose::Generate, string $account = 'test'): ProviderOperationPlan
{
    $ctx = new PinnedLlmContext($provider, $account, $provider === 'gemini' ? 'v1beta' : 'v1', 'test-model', 'policy/1', [], []);
    $price = new PricingSnapshot('USD', 'test/1', $purpose, 1000, 100, 100, true, 100000, 200000, 200000, 0, 0, 0, 0, 'test', '2099-12-31T23:59:59Z');

    return new ProviderOperationPlan(new RequestIdentity(str_repeat('b', 64), $input, $purpose, 0, '00000000-0000-4000-8000-000000000001'), $ctx, $price, 'test');
}

function batchWire(string $provider, string $document, string $account = 'test'): ProviderWireRequest
{
    $plan = batchTestPlan($provider, hash('sha256', $document), account: $account);
    $origin = 'https://test.invalid';
    $open = $provider === 'openai';

    return new ProviderWireRequest($plan, 'POST', $origin.($open ? '/v1/responses' : '/v1beta/models/test-model:generateContent'),
        $origin, $open ? ['model' => 'test-model', 'input' => $document] : ['contents' => [['parts' => [['text' => $document]]]]],
        authScheme: $open ? AuthHeaderScheme::Bearer : AuthHeaderScheme::XGoogApiKey);
}

test('openai submits canonical JSONL and correlates output and error files independently of row order', function (): void {
    $one = batchWire('openai', "one\ntwo");
    $two = batchWire('openai', 'three');
    $batch = new DirectBatch([$one, $two]);
    $upload = $batch->upload(batchTestPlan('openai', $batch->inputHash(OperationPurpose::FileUpload), OperationPurpose::FileUpload));
    expect($upload->endpoint)->toEndWith('/v1/files')->and($upload->body)->toContain('name="purpose"', 'batch', 'one\ntwo')
        ->and($batch->hash)->toBe(new DirectBatch([$two, $one])->hash);
    $submit = $batch->submit(batchTestPlan('openai', $batch->inputHash(OperationPurpose::Generate, 'file-abc')), 'file-abc');
    expect($submit->endpoint)->toEndWith('/v1/batches')->and($submit->body)->toContain('file-abc', '24h', $batch->hash);
    $poll = $batch->poll(batchTestPlan('openai', $batch->inputHash(OperationPurpose::Lookup, 'batch_123'), OperationPurpose::Lookup), 'batch_123');
    expect($poll->method)->toBe('GET')->and($poll->endpoint)->toEndWith('/v1/batches/batch_123');
    $job = json_encode(['id' => 'batch_123', 'status' => 'completed', 'output_file_id' => 'file-out', 'error_file_id' => 'file-err', 'metadata' => ['manifest' => $batch->hash]], JSON_THROW_ON_ERROR);
    $first = $one->operation->identity->logicalKey;
    $second = $two->operation->identity->logicalKey;
    $success = json_encode(['custom_id' => $second, 'response' => ['status_code' => 200, 'body' => ['usage' => ['total_tokens' => 128]]]], JSON_THROW_ON_ERROR);
    $failure = json_encode(['custom_id' => $first, 'error' => ['code' => 'batch_expired']], JSON_THROW_ON_ERROR);
    $result = $batch->inspect('batch_123', $job, ['file-out' => $success, 'file-err' => $failure]);
    expect($result['missing'])->toBe([])->and($result['items'][$second])->toContain('128')
        ->and($result['items'][$first])->toContain('batch_expired')
        ->and($batch->inspect('batch_123', $job, ['file-out' => $success])['missing'])->toBe([$first])
        ->and(fn (): array => $batch->inspect('batch_123', $job, ['file-out' => $success, 'file-err' => $success]))->toThrow(InvalidArgumentException::class)
        ->and(fn (): array => $batch->inspect('batch_123', $job, ['file-unknown' => $success]))->toThrow(InvalidArgumentException::class);
});

test('gemini creates an inline batch and distinguishes pending, failed and complete rows', function (): void {
    $input = batchWire('gemini', 'Текст');
    $batch = new DirectBatch([$input]);
    $wire = $batch->submit(batchTestPlan('gemini', $batch->inputHash(OperationPurpose::Generate)));
    $key = $input->operation->identity->logicalKey;
    expect($wire->endpoint)->toEndWith('/v1beta/models/test-model:batchGenerateContent')
        ->and($wire->body)->toContain('Текст', $key)
        ->and($batch->inspect('batches/abc', '{"name":"batches/abc","metadata":{"state":"JOB_STATE_RUNNING"}}')['terminal'])->toBeFalse();
    $result = $batch->inspect('batches/abc', '{"name":"batches/abc","done":true,"metadata":{"state":"JOB_STATE_SUCCEEDED","displayName":"'.$batch->hash.'"},"response":{"inlinedResponses":{"inlinedResponses":[{"response":{"usageMetadata":{"totalTokenCount":35}}}]}}}');
    expect($result['items'][$key])->toContain('35')->and($result['missing'])->toBe([]);
    $failed = $batch->inspect('batches/abc', '{"name":"batches/abc","done":true,"metadata":{"state":"JOB_STATE_FAILED"}}');
    expect($failed['missing'])->toBe([$key])->and($failed['items'])->toBe([]);
});

test('batch rejects duplicate requests, account drift and unbound remote identifiers', function (): void {
    $one = batchWire('openai', 'a');
    $batch = new DirectBatch([$one]);
    expect(fn (): DirectBatch => new DirectBatch([$one, $one]))->toThrow(InvalidArgumentException::class)
        ->and(fn (): DirectBatch => new DirectBatch([$one, batchWire('openai', 'b', 'other')]))->toThrow(InvalidArgumentException::class)
        ->and(fn (): ProviderWireRequest => $batch->submit(batchTestPlan('openai', str_repeat('c', 64)), 'file-abc'))->toThrow(InvalidArgumentException::class)
        ->and(fn (): ProviderWireRequest => $batch->submit(batchTestPlan('openai', str_repeat('c', 64)), 'file-../x'))->toThrow(InvalidArgumentException::class);
});
