<?php

declare(strict_types=1);

namespace ControLlm\Core\Tests\Unit;

use ControLlm\Application\Execution\ProviderGenerationInput;
use ControLlm\Application\Execution\ProviderOperationPlan;
use ControLlm\Application\Execution\ProviderWireRequest;
use ControLlm\Application\Providers\GeminiGenerateContentClient;
use ControLlm\Application\Providers\GeminiInteractionsClient;
use ControLlm\Application\Providers\GeminiWireCodec;
use ControLlm\Domain\Dto\Cache\FileAssetKey;
use ControLlm\Domain\Dto\Cache\ProviderCapabilities;
use ControLlm\Domain\Dto\Cache\ProviderFileAsset;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\PricingSnapshot;
use ControLlm\Domain\Dto\Requests\PromptSnapshot;
use ControLlm\Domain\Dto\Requests\RequestIdentity;
use ControLlm\Domain\Dto\Schema\ProviderSchema;
use ControLlm\Domain\Enums\AuthHeaderScheme;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Errors\OperationDenied;
use InvalidArgumentException;

/**
 * @param  array<string, bool|int|string|null>  $options
 * @param  array<string, bool|int|string|null>  $thinking
 */
function geminiContext(string $model = 'gemini-3-pro', string $apiVersion = 'v1beta', array $options = [], array $thinking = []): PinnedLlmContext
{
    return new PinnedLlmContext('gemini', 'fixture', $apiVersion, $model, 'policy/1', ['max_output_tokens' => 100, ...$options], $thinking);
}

function geminiCapabilities(PinnedLlmContext $context, string $surface = 'generateContent', bool $files = true): ProviderCapabilities
{
    return new ProviderCapabilities($context, $surface, 'v1', '2099-12-31T23:59:59Z', $files, true, false, 1, 1024, 3600, 'test');
}

function geminiFile(PinnedLlmContext $context, string $state = 'ACTIVE'): ProviderFileAsset
{
    $key = new FileAssetKey($context, hash('sha256', 'document'), 'application/pdf');

    return new ProviderFileAsset($key, 'https://generativelanguage.googleapis.com/'.$context->apiVersion.'/files/abc-123', $state, '2099-12-31T23:59:59Z', 2048);
}

/** @param  list<ProviderFileAsset>  $files */
function geminiPlan(PinnedLlmContext $context, ?ProviderCapabilities $capabilities = null, array $files = [], OperationPurpose $purpose = OperationPurpose::Generate): ProviderOperationPlan
{
    $schema = new ProviderSchema(['type' => 'object', 'properties' => ['ok' => ['type' => 'boolean']]], [], str_repeat('c', 64));
    $pricing = new PricingSnapshot('USD', 'test/1', $purpose, 1000, 100, 100, true, 100_000, 200_000, 200_000, 0, 0, 0, 0, 'test', '2099-12-31T23:59:59Z');

    return new ProviderOperationPlan(
        new RequestIdentity(str_repeat('a', 64), str_repeat('b', 64), $purpose, 0, '00000000-0000-4000-8000-000000000001'),
        $context, $pricing, 'correlation',
        generation: new ProviderGenerationInput(new PromptSnapshot('fixed instructions', 1), 'document text', $schema, $files, capabilities: $capabilities),
    );
}

/** @return array<string, mixed> */
function geminiBody(string $json): array
{
    $decoded = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    expect($decoded)->toBeArray();

    return $decoded;
}

it('compiles a generateContent request with schema, sampling and thinking options', function (): void {
    $context = geminiContext(options: ['temperature' => '0.4', 'top_p' => '0.9', 'top_k' => 40], thinking: ['budget' => 512, 'include_thoughts' => false]);
    $wire = new GeminiGenerateContentClient('https://generativelanguage.googleapis.com/')->compile(geminiPlan($context));
    $body = geminiBody($wire->body);

    expect($wire->method)->toBe('POST')
        ->and($wire->endpoint)->toBe('https://generativelanguage.googleapis.com/v1beta/models/gemini-3-pro:generateContent')
        ->and($wire->authScheme)->toBe(AuthHeaderScheme::XGoogApiKey)
        ->and($body['systemInstruction'])->toEqual(['parts' => [['text' => 'fixed instructions']]])
        ->and($body['contents'])->toEqual([['role' => 'user', 'parts' => [['text' => 'document text']]]])
        ->and($body['generationConfig'])->toMatchArray([
            'maxOutputTokens' => 100,
            'responseMimeType' => 'application/json',
            'temperature' => 0.4,
            'topP' => 0.9,
            'topK' => 40,
            'thinkingConfig' => ['thinkingBudget' => 512, 'includeThoughts' => false],
        ]);
});

it('validates but never sends sampling options to Gemini 4 and normalizes its thinking level', function (): void {
    $context = geminiContext('gemini-4-pro', 'v1', ['temperature' => '1'], ['level' => 'High']);
    $config = geminiBody(new GeminiGenerateContentClient()->compile(geminiPlan($context))->body)['generationConfig'];

    expect($config)->not->toHaveKeys(['temperature', 'topP', 'topK'])
        ->and($config['thinkingConfig'])->toEqual(['thinkingLevel' => 'HIGH']);
});

it('rejects generateContent options that the pinned model cannot honour', function (PinnedLlmContext $context): void {
    expect(fn (): ProviderWireRequest => new GeminiGenerateContentClient()->compile(geminiPlan($context)))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'unknown option' => fn (): PinnedLlmContext => geminiContext(options: ['seed' => 1]),
    'unsupported api version' => fn (): PinnedLlmContext => geminiContext(apiVersion: 'v2'),
    'gemini 4 on v1beta' => fn (): PinnedLlmContext => geminiContext('gemini-4-pro', 'v1beta'),
    'temperature above range' => fn (): PinnedLlmContext => geminiContext(options: ['temperature' => '2.5']),
    'non-numeric top_p' => fn (): PinnedLlmContext => geminiContext(options: ['top_p' => 'high']),
    'zero top_k' => fn (): PinnedLlmContext => geminiContext(options: ['top_k' => 0]),
    'bad media resolution' => fn (): PinnedLlmContext => geminiContext(options: ['media_resolution' => 'ULTRA']),
    'thinking budget on gemini 4' => fn (): PinnedLlmContext => geminiContext('gemini-4-pro', 'v1', thinking: ['budget' => 100]),
    'unknown thinking level' => fn (): PinnedLlmContext => geminiContext(thinking: ['level' => 'turbo']),
    'budget and level together' => fn (): PinnedLlmContext => geminiContext(thinking: ['budget' => 100, 'level' => 'low']),
    'banned model' => fn (): PinnedLlmContext => geminiContext('gemini-3-pro-latest'),
]);

it('attaches only owned, active files and fails closed without file capabilities', function (): void {
    $context = geminiContext('gemini-4-pro', 'v1');
    $file = geminiFile($context);
    $body = geminiBody(new GeminiGenerateContentClient()->compile(geminiPlan($context, geminiCapabilities($context), [$file]))->body);

    expect($body['contents'][0]['parts'])->toEqual([
        ['fileData' => ['mimeType' => 'application/pdf', 'fileUri' => $file->uri]],
        ['text' => 'document text'],
    ])->and($body['generationConfig']['mediaResolution'])->toBe('MEDIA_RESOLUTION_HIGH');

    $client = new GeminiGenerateContentClient;
    $other = geminiFile(new PinnedLlmContext('gemini', 'other-account', 'v1', 'gemini-4-pro', 'policy/1', ['max_output_tokens' => 100], []));
    expect(fn (): ProviderWireRequest => $client->compile(geminiPlan($context, null, [$file])))->toThrow(OperationDenied::class, 'capability_configuration_hold')
        ->and(fn (): ProviderWireRequest => $client->compile(geminiPlan($context, geminiCapabilities($context, files: false), [$file])))->toThrow(OperationDenied::class, 'files_unsupported')
        ->and(fn (): ProviderWireRequest => $client->compile(geminiPlan($context, geminiCapabilities($context), [geminiFile($context, 'PROCESSING')])))->toThrow(OperationDenied::class, 'file_asset_unavailable')
        ->and(fn (): ProviderWireRequest => $client->compile(geminiPlan($context, geminiCapabilities($context), [$other])))->toThrow(InvalidArgumentException::class, 'different provider');
});

it('decodes generateContent answers without passing thoughts, refusals or tool output to the parser', function (): void {
    $client = new GeminiGenerateContentClient;
    $answer = $client->decode('{"candidates":[{"finishReason":"STOP","content":{"parts":[{"text":"draft","thought":true},{"text":"{\"ok\":"},{"text":"true}","thoughtSignature":"sig"}]}}]}');

    expect($answer->modelJson)->toBe('{"ok":true}')
        ->and($answer->finishReason)->toBe('STOP')
        ->and($answer->unexpectedContent)->toBeFalse()
        ->and($client->decode('{"promptFeedback":{"blockReason":"SAFETY"}}')->finishReason)->toBe('REFUSAL')
        ->and($client->decode('{"candidates":[{"finishReason":"STOP"},{"finishReason":"STOP"}]}')->unexpectedContent)->toBeTrue()
        ->and($client->decode('{"candidates":[{"content":{"parts":[]}}]}')->unexpectedContent)->toBeTrue()
        ->and($client->decode('{"candidates":[{"finishReason":"STOP","content":{"parts":[{"functionCall":{"name":"x"}}]}}]}')->unexpectedContent)->toBeTrue()
        ->and($client->decode('"text"')->unexpectedContent)->toBeTrue();
});

it('compiles Interactions requests only for an explicit v1 surface and validates every pinned option', function (): void {
    $context = geminiContext('gemini-4-pro', 'v1', ['api_surface' => 'interactions', 'temperature' => '0.3'], ['effort' => 'Medium']);
    $wire = new GeminiInteractionsClient()->compileGeneration(geminiPlan($context, geminiCapabilities($context, 'interactions')), 'https://generativelanguage.googleapis.com');
    $body = geminiBody($wire->body);

    expect($wire->endpoint)->toBe('https://generativelanguage.googleapis.com/v1/interactions')
        ->and($body['model'])->toBe('gemini-4-pro')
        ->and($body['generation_config'])->toEqual(['max_output_tokens' => 100, 'thinking_level' => 'medium', 'thinking_summaries' => 'none'])
        ->and($body['input'])->toEqual([['type' => 'text', 'text' => 'document text']])
        ->and($body['response_format']['mime_type'])->toBe('application/json');

    $client = new GeminiInteractionsClient;
    $implicit = geminiContext('gemini-4-pro', 'v1');
    $hot = geminiContext('gemini-4-pro', 'v1', ['api_surface' => 'interactions', 'temperature' => '9']);
    $beta = geminiContext('gemini-4-pro', 'v1beta', ['api_surface' => 'interactions']);
    expect(fn (): ProviderWireRequest => $client->compileGeneration(geminiPlan($implicit), ''))->toThrow(InvalidArgumentException::class, 'api_surface')
        ->and(fn (): ProviderWireRequest => $client->compileGeneration(geminiPlan($hot), ''))->toThrow(InvalidArgumentException::class, 'bounds')
        ->and(fn (): ProviderWireRequest => $client->compileGeneration(geminiPlan($beta), ''))->toThrow(InvalidArgumentException::class);
});

it('never attaches Interactions files without capabilities that allow them', function (): void {
    $context = geminiContext('gemini-4-pro', 'v1', ['api_surface' => 'interactions']);
    $file = geminiFile($context);
    $client = new GeminiInteractionsClient;
    $body = geminiBody($client->compileGeneration(geminiPlan($context, geminiCapabilities($context, 'interactions'), [$file]), '')->body);

    expect($body['input'][0])->toEqual(['type' => 'document', 'uri' => $file->uri, 'mime_type' => 'application/pdf'])
        ->and(fn (): ProviderWireRequest => $client->compileGeneration(geminiPlan($context, null, [$file]), ''))->toThrow(OperationDenied::class, 'capability_configuration_hold')
        ->and(fn (): ProviderWireRequest => $client->compilePageSlice(geminiPlan($context, null, [$file]), $file, 1, 2))->toThrow(OperationDenied::class, 'capability_configuration_hold')
        ->and(fn (): ProviderWireRequest => $client->compileGeneration(geminiPlan($context, geminiCapabilities($context, 'interactions', false), [$file]), ''))->toThrow(OperationDenied::class, 'files_unsupported');
});

it('builds page slices and continuations from the pinned file only', function (): void {
    $context = geminiContext('gemini-4-pro', 'v1', ['api_surface' => 'interactions']);
    $file = geminiFile($context);
    $plan = geminiPlan($context, geminiCapabilities($context, 'interactions'), [$file]);
    $client = new GeminiInteractionsClient;
    $slice = geminiBody($client->compilePageSlice($plan, $file->uri, 2, 4, ['page_text', 'page_text'], 'medium', previousInteractionId: 'int_1')->body);
    $continuation = geminiBody($client->compileContinuation($plan, 'int_7')->body);

    expect($slice['previous_interaction_id'])->toBe('int_1')
        ->and($slice['input'][0]['processing']['page_options'])->toEqual(['start_page' => 2, 'end_page' => 4, 'content_layers' => ['page_text']])
        ->and($slice['input'][0]['resolution'])->toBe('medium')
        ->and($continuation['previous_interaction_id'])->toBe('int_7')
        ->and($continuation['input'])->toEqual([['type' => 'text', 'text' => 'document text']])
        ->and(fn (): ProviderWireRequest => $client->compilePageSlice($plan, 'https://generativelanguage.googleapis.com/v1/files/other', 1, 1))->toThrow(OperationDenied::class, 'file_asset_unavailable')
        ->and(fn (): ProviderWireRequest => $client->compilePageSlice($plan, $file, 3, 2))->toThrow(InvalidArgumentException::class, 'page_options')
        ->and(fn (): ProviderWireRequest => $client->compilePageSlice($plan, $file, 1, 1, ['audio']))->toThrow(InvalidArgumentException::class, 'content_layer')
        ->and(fn (): ProviderWireRequest => $client->compilePageSlice($plan, $file, 1, 1, resolution: 'ultra'))->toThrow(InvalidArgumentException::class, 'resolution')
        ->and(fn (): ProviderWireRequest => $client->compilePageSlice($plan, $file, 1, 1, mimeType: 'image/png'))->toThrow(InvalidArgumentException::class, 'mimeType')
        ->and(fn (): ProviderWireRequest => $client->compileContinuation($plan, 'bad id!'))->toThrow(InvalidArgumentException::class, 'previous_interaction_id');

    $pinned = geminiPlan(geminiContext('gemini-4-pro', 'v1', ['api_surface' => 'interactions', 'previous_interaction_id' => 'int_1']));
    expect(fn (): ProviderWireRequest => $client->compileContinuation($pinned, 'int_2'))->toThrow(InvalidArgumentException::class, 'Contradictory');
});

it('decodes Interactions outcomes into the shared generation response', function (): void {
    $client = new GeminiInteractionsClient;
    $done = $client->decode('{"id":"int_9","status":"completed","outputs":[{"type":"thought"},{"type":"text","text":"{\"ok\":true}"}]}');

    expect($done->modelJson)->toBe('{"ok":true}')
        ->and($done->finishReason)->toBe('STOP')
        ->and($done->interactionId)->toBe('int_9')
        ->and($client->decode('{"status":"incomplete","incomplete_details":{"reason":"max_output_tokens"}}')->finishReason)->toBe('MAX_TOKENS')
        ->and($client->decode('{"status":"incomplete","incomplete_reason":"safety"}')->finishReason)->toBe('SAFETY')
        ->and($client->decode('{"status":"incomplete","incomplete_reason":"other"}')->unexpectedContent)->toBeTrue()
        ->and($client->decode('{"status":"completed","outputs":[{"type":"refusal"}]}')->finishReason)->toBe('REFUSAL')
        ->and($client->decode('{"status":"completed","outputs":[{"type":"function_call"}]}')->unexpectedContent)->toBeTrue()
        ->and($client->decode('{"status":"in_progress"}')->unexpectedContent)->toBeTrue()
        ->and($client->isUncachedGenerationBody('{"cached_content":"x"}'))->toBeFalse()
        ->and($client->isUncachedGenerationBody('{"input":[]}'))->toBeTrue()
        ->and($client->isUncachedGenerationBody('not json'))->toBeFalse();
});

it('routes the unified codec by the pinned surface and refuses contradictions', function (): void {
    $codec = new GeminiWireCodec;
    $interactions = geminiContext('gemini-4-pro', 'v1', ['api_surface' => 'interactions']);
    $generate = geminiContext('gemini-4-pro', 'v1', ['api_surface' => 'generateContent']);

    expect($codec->compileGeneration(geminiPlan($interactions, geminiCapabilities($interactions, 'interactions')), '')->endpoint)->toEndWith('/v1/interactions')
        ->and($codec->compileGeneration(geminiPlan(geminiContext()), '')->endpoint)->toEndWith(':generateContent')
        ->and($codec->isUncachedGenerationBody('{"cachedContent":"cachedContents/a"}'))->toBeFalse()
        ->and(fn (): ProviderWireRequest => $codec->compileGeneration(geminiPlan(geminiContext('gemini-4-pro', 'v1'), geminiCapabilities(geminiContext('gemini-4-pro', 'v1'), 'interactions')), ''))->toThrow(InvalidArgumentException::class, 'explicit')
        ->and(fn (): ProviderWireRequest => $codec->compileGeneration(geminiPlan($generate, geminiCapabilities($generate, 'interactions')), ''))->toThrow(InvalidArgumentException::class, 'explicit')
        ->and(fn (): ProviderWireRequest => $codec->compileGeneration(geminiPlan($interactions, geminiCapabilities($interactions)), ''))->toThrow(InvalidArgumentException::class, 'disagrees')
        ->and(fn (): ProviderWireRequest => $codec->compileGeneration(geminiPlan(geminiContext(options: ['api_surface' => 'batch'])), ''))->toThrow(InvalidArgumentException::class, 'api_surface');
});
