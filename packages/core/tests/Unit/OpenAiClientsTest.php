<?php

declare(strict_types=1);

namespace ControLlm\Core\Tests\Unit;

use ControLlm\Application\Execution\ProviderGenerationInput;
use ControLlm\Application\Execution\ProviderOperationPlan;
use ControLlm\Application\Execution\ProviderWireRequest;
use ControLlm\Application\Providers\OpenAiChatCompletionsClient;
use ControLlm\Application\Providers\OpenAiFileClient;
use ControLlm\Application\Providers\OpenAiReceiptPolicy;
use ControLlm\Application\Providers\OpenAiResponsesClient;
use ControLlm\Domain\Dto\Cache\FileAssetKey;
use ControLlm\Domain\Dto\Cache\ProviderCapabilities;
use ControLlm\Domain\Dto\Cache\ProviderFileAsset;
use ControLlm\Domain\Dto\Requests\AuthorizedProviderOperation;
use ControLlm\Domain\Dto\Requests\InlineFileAttachment;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\PricingSnapshot;
use ControLlm\Domain\Dto\Requests\PromptSnapshot;
use ControLlm\Domain\Dto\Requests\ProviderCall;
use ControLlm\Domain\Dto\Requests\RequestIdentity;
use ControLlm\Domain\Dto\Requests\VerifiedReceipt;
use ControLlm\Domain\Dto\Schema\ProviderSchema;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Errors\OperationDenied;
use InvalidArgumentException;

function openAiClientPlan(
    OperationPurpose $purpose,
    int $reuses = 1,
    string $reserved = 'none',
    bool $breakpoints = true,
    ?FileAssetKey $file = null,
    array $thinking = ['effort' => 'medium'],
): ProviderOperationPlan {
    $ctx = new PinnedLlmContext('openai', 'fixture', 'v1', 'test-model', 'policy/1', [
        'max_output_tokens' => 100,
        'temperature' => '0.5',
        'expected_prefix_reuses' => $reuses,
        'prompt_cache_ttl' => '30m',
    ], $thinking);
    $caps = new ProviderCapabilities($ctx, 'responses', 'v1', '2099-12-31T23:59:59Z', true, false, false, 1, 1024, 3600, 'test', ['30m'], $breakpoints);
    $schema = new ProviderSchema(['type' => 'object', 'properties' => ['ok' => ['type' => 'boolean']]], [], str_repeat('c', 64));
    $pricing = new PricingSnapshot('USD', 'test/1', $purpose, 1000, 100, 100, true, 100_000, 200_000, 200_000, 0, 0, 0, 0, 'test', '2099-12-31T23:59:59Z',
        schemaVersion: 2, cacheWrite30mPerMillion: 125_000, plannedCacheTtl: $reserved);

    return new ProviderOperationPlan(
        new RequestIdentity(str_repeat('a', 64), $file?->hash ?? str_repeat('b', 64), $purpose, 0, '00000000-0000-4000-8000-000000000001'),
        $ctx, $pricing, 'correlation',
        generation: $file === null ? new ProviderGenerationInput(new PromptSnapshot('fixed instructions', 1), 'document', $schema, capabilities: $caps) : null,
    );
}

it('uses strict schemas and omits sampling parameters with reasoning in both codecs', function (): void {
    $plan = openAiClientPlan(OperationPurpose::Generate);
    $chat = json_decode((new OpenAiChatCompletionsClient)->compileGeneration($plan, '')->body, true, flags: JSON_THROW_ON_ERROR);
    $response = json_decode((new OpenAiResponsesClient)->compileGeneration($plan, '')->body, true, flags: JSON_THROW_ON_ERROR);
    expect($chat['response_format']['json_schema']['schema']['additionalProperties'])->toBeFalse()
        ->and($response['text']['format']['schema']['additionalProperties'])->toBeFalse()
        ->and($response['prompt_cache_options'])->toBe(['mode' => 'explicit'])
        ->and($chat)->not->toHaveKey('temperature')
        ->and($response)->not->toHaveKey('temperature');
});

it('matches count and generation inputs and binds the breakpoint to a supported reservation', function (): void {
    $client = new OpenAiResponsesClient;
    $generate = $client->compileGeneration(openAiClientPlan(OperationPurpose::Generate, 3, '30m'), '');
    $count = $client->compileInputTokenCount(openAiClientPlan(OperationPurpose::InputTokenCount, 3, '30m'));
    $body = json_decode($generate->body, true, flags: JSON_THROW_ON_ERROR);
    $countBody = json_decode($count->body, true, flags: JSON_THROW_ON_ERROR);

    expect($client->isUncachedGenerationBody($generate->body))->toBeFalse()
        ->and($body['input'][0]['role'])->toBe('developer')
        ->and($body['input'][0]['content'][0]['prompt_cache_breakpoint'])->toBe(['mode' => 'explicit', 'ttl' => '30m'])
        ->and($body['input'][1]['content'][0])->not->toHaveKey('prompt_cache_breakpoint')
        ->and($countBody['input'])->toBe($body['input'])
        ->and($countBody['text'])->toBe($body['text'])
        ->and($countBody)->not->toHaveKey('max_output_tokens')
        ->and(fn (): ProviderWireRequest => $client->compileGeneration(openAiClientPlan(OperationPurpose::Generate, 3), ''))->toThrow(InvalidArgumentException::class, 'plannedCacheTtl')
        ->and(fn (): ProviderWireRequest => $client->compileGeneration(openAiClientPlan(OperationPurpose::Generate, 3, '30m', false), ''))->toThrow(InvalidArgumentException::class, 'prompt_cache_breakpoint');
});

it('does not pass partial JSON or tool requests to the structured parser', function (): void {
    $client = new OpenAiResponsesClient;
    $partial = $client->decode('{"status":"incomplete","incomplete_details":{"reason":"max_output_tokens"},"output_text":"{"}');
    $tool = '{"choices":[{"finish_reason":"tool_calls","message":{"tool_calls":[{}]}}]}';
    expect($partial->finishReason)->toBe('MAX_TOKENS')
        ->and($partial->modelJson)->toBe('')
        ->and($client->decode('{"status":"incomplete","incomplete_details":{"reason":"content_filter"}}')->finishReason)->toBe('SAFETY')
        ->and($client->decode('{"status":"completed","output":[{"type":"function_call"}]}')->unexpectedContent)->toBeTrue()
        ->and($client->decode($tool)->unexpectedContent)->toBeTrue()
        ->and((new OpenAiChatCompletionsClient)->decode($tool)->finishReason)->toBe('UNSUPPORTED');
});

it('requires the same pinned file for lookup and deletion', function (): void {
    $client = new OpenAiFileClient;
    $plan = openAiClientPlan(OperationPurpose::Generate);
    $caps = $plan->generation->capabilities;
    $key = new FileAssetKey($plan->context, hash('sha256', 'document'), 'application/pdf');
    $asset = new ProviderFileAsset($key, 'openai://files/file-doc', 'ACTIVE', '2099-12-31T23:59:59Z', 8);
    $lookup = openAiClientPlan(OperationPurpose::Lookup, file: $key);
    $delete = openAiClientPlan(OperationPurpose::Delete, file: $key);
    $other = new FileAssetKey($plan->context, hash('sha256', 'other'), 'application/pdf');
    expect($client->lookupFile($lookup, $key, 'file-doc', $caps)->method)->toBe('GET')
        ->and($client->deleteFile($delete, $key, $asset, $caps)->method)->toBe('DELETE')
        ->and(fn (): ProviderWireRequest => $client->deleteFile($lookup, $key, $asset, $caps))->toThrow(OperationDenied::class)
        ->and(fn (): ProviderWireRequest => $client->deleteFile($delete, $other, $asset, $caps))->toThrow(OperationDenied::class, 'asset_delete_identity_drift');
});

it('preserves the maximum reasoning level without sampling and rejects unrecognized efforts', function (): void {
    $client = new OpenAiChatCompletionsClient;
    foreach (['effort', 'level'] as $option) {
        $plan = openAiClientPlan(OperationPurpose::Generate, thinking: [$option => 'max']);
        $body = json_decode($client->compileGeneration($plan, '')->body, true, flags: JSON_THROW_ON_ERROR);
        expect($body['reasoning_effort'] ?? null)->toBe('max')
            ->and($body)->not->toHaveKey('temperature');
    }

    $invalid = openAiClientPlan(OperationPurpose::Generate, thinking: ['effort' => 'unknown']);
    expect(fn (): ProviderWireRequest => $client->compileGeneration($invalid, ''))->toThrow(InvalidArgumentException::class);
});

it('discards truncated chat output and incomplete response messages', function (): void {
    $chat = (new OpenAiChatCompletionsClient)->decode('{"choices":[{"finish_reason":"length","message":{"content":"partial"}}]}');
    $response = (new OpenAiResponsesClient)->decode('{"status":"completed","output":[{"type":"message","status":"incomplete","content":[{"type":"output_text","text":"partial"}]}]}');
    expect($chat->finishReason)->toBe('MAX_TOKENS')
        ->and($chat->modelJson)->toBe('')
        ->and($response->unexpectedContent)->toBeTrue()
        ->and($response->modelJson)->toBe('');
});

it('validates cache planning against the reservation', function (): void {
    expect(OpenAiResponsesClient::resolvePlannedCacheTtl(1, '12h'))->toBe('none')
        ->and(OpenAiResponsesClient::resolvePlannedCacheTtl(2))->toBe('30m')
        ->and(OpenAiResponsesClient::resolvePlannedCacheTtl(2, '12h', '12h'))->toBe('12h')
        ->and(fn (): string => OpenAiResponsesClient::resolvePlannedCacheTtl(0))->toThrow(InvalidArgumentException::class)
        ->and(fn (): string => OpenAiResponsesClient::resolvePlannedCacheTtl(2, 'none'))->toThrow(InvalidArgumentException::class)
        ->and(fn (): string => OpenAiResponsesClient::resolvePlannedCacheTtl(2, '24h'))->toThrow(InvalidArgumentException::class);
});

it('binds file references to usable assets and enforces the combined attachment limit', function (): void {
    $plan = openAiClientPlan(OperationPurpose::Generate);
    $input = $plan->generation;
    $key = new FileAssetKey($plan->context, hash('sha256', 'document'), 'application/pdf');
    $inline = InlineFileAttachment::fromBytes('sample.pdf', 'pdf');
    $client = new OpenAiResponsesClient;
    $compile = static function (?int $size, string $state = 'ACTIVE', string $uri = 'openai://files/file-doc') use ($plan, $input, $key, $inline, $client): array {
        $asset = new ProviderFileAsset($key, $uri, $state, '2099-12-31T23:59:59Z', $size);
        $operation = new ProviderOperationPlan(
            $plan->identity, $plan->context, $plan->pricing, 'correlation',
            generation: new ProviderGenerationInput($input->system, $input->user, $input->schema, [$asset], capabilities: $input->capabilities, inlineFiles: [$inline]),
        );

        return json_decode($client->compileGeneration($operation, '')->body, true, flags: JSON_THROW_ON_ERROR)['input'][1]['content'];
    };
    $parts = $compile(10);
    expect($parts[0]['file_id'])->toBe('file-doc')
        ->and($parts[0]['detail'])->toBe('high')
        ->and($parts[1]['filename'])->toBe('sample.pdf')
        ->and($parts[1]['file_data'])->toBe($inline->dataUri())
        ->and(fn (): array => $compile(null))->toThrow(InvalidArgumentException::class, 'fileSizeBytes')
        ->and(fn (): array => $compile(InlineFileAttachment::MAX_DECODED_BYTES))->toThrow(InvalidArgumentException::class, '50 MiB')
        ->and(fn (): array => $compile(10, 'PROCESSING'))->toThrow(OperationDenied::class)
        ->and(fn (): array => $compile(10, 'ACTIVE', 'https://files.example.test/doc'))->toThrow(OperationDenied::class);
});

it('uses sampling only for supported non-reasoning requests', function (): void {
    $plan = openAiClientPlan(OperationPurpose::Generate, thinking: ['effort' => 'none']);
    foreach ([new OpenAiChatCompletionsClient, new OpenAiResponsesClient] as $client) {
        $wire = $client->compileGeneration($plan, '');
        $body = json_decode($wire->body, true, flags: JSON_THROW_ON_ERROR);
        expect($body['temperature'])->toBe(0.5)
            ->and($client->isUncachedGenerationBody($wire->body))->toBeTrue();
    }
    expect(OpenAiResponsesClient::isAllowedEffort('o3-mini', 'none'))->toBeFalse()
        ->and(OpenAiResponsesClient::isAllowedEffort('gpt-6-luna', 'minimal'))->toBeFalse()
        ->and(OpenAiResponsesClient::isAllowedEffort('GPT-6-Luna-2026-06-01', 'minimal'))->toBeFalse()
        ->and(OpenAiResponsesClient::isAllowedEffort('gpt-6-luna', 'none'))->toBeTrue()
        ->and(OpenAiResponsesClient::isAllowedEffort('gpt-6-luna', 'low'))->toBeTrue();
});

it('preserves partial text only on verified length receipts without making it a completed result', function (string $finish, array $message, string $reason, string $fragment): void {
    $body = json_encode([
        'choices' => [['finish_reason' => $finish, 'message' => $message]],
        'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 20],
    ], JSON_THROW_ON_ERROR);
    $assessment = (new OpenAiReceiptPolicy)->assess(OperationPurpose::Generate, 200, $body);
    $hash = hash('sha256', $body);
    $call = new ProviderCall(
        new AuthorizedProviderOperation('logical', 'physical', 1, 'token', 'owner', 1, 'reservation'),
        OperationPurpose::Generate, str_repeat('a', 64), str_repeat('b', 64), openAiClientPlan(OperationPurpose::Generate)->context,
        'USD', 'period', '0.10000000', 'completed', true, 'receipt', 'local', 'r.json', $hash, 'success', $assessment,
    );
    $client = new OpenAiChatCompletionsClient;
    $result = $client->decodeGeneration(new VerifiedReceipt($call, $hash, 200, $body, $assessment));
    expect($result->finishReason)->toBe($reason)
        ->and($result->modelJson)->toBe($fragment)
        ->and($result->unexpectedContent)->toBe($reason === 'UNSUPPORTED')
        ->and($client->decode($body)->modelJson)->toBe('');
})->with([
    'partial JSON' => ['length', ['content' => '{"ok":'], 'MAX_TOKENS', '{"ok":'],
    'text parts' => ['length', ['content' => [['type' => 'text', 'text' => '{"ok"'], ['type' => 'text', 'text' => ':']]], 'MAX_TOKENS', '{"ok":'],
    'missing text' => ['length', ['content' => null], 'MAX_TOKENS', ''],
    'refusal' => ['length', ['content' => 'partial', 'refusal' => 'refused'], 'REFUSAL', ''],
    'tool call' => ['length', ['content' => 'partial', 'tool_calls' => [['id' => 'a']]], 'UNSUPPORTED', ''],
    'safety' => ['content_filter', ['content' => 'partial'], 'SAFETY', ''],
    'unknown' => ['other', ['content' => 'partial'], 'UNSUPPORTED', ''],
]);
