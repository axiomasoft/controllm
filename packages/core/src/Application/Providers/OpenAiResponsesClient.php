<?php

declare(strict_types=1);

namespace ControLlm\Application\Providers;

use ControLlm\Application\Execution\ProviderOperationPlan;
use ControLlm\Application\Execution\ProviderWireRequest;
use ControLlm\Application\Schema\OpenAiStrictSchemaCompiler;
use ControLlm\Configuration\WireOptions;
use ControLlm\Contracts\Providers\ProviderWireCodec;
use ControLlm\Domain\Dto\Requests\GenerationResponse;
use ControLlm\Domain\Dto\Requests\InlineFileAttachment;
use ControLlm\Domain\Dto\Requests\VerifiedReceipt;
use ControLlm\Domain\Enums\AuthHeaderScheme;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Errors\OperationDenied;
use ControLlm\Infrastructure\Eloquent\LlmModel;
use InvalidArgumentException;
use JsonException;
use Override;
use Packman\Attributes\Api;
use stdClass;

/**
 * Pure REST codec for OpenAI Responses API (`POST /v1/responses`).
 */
#[Api(since: '1.0')]
final readonly class OpenAiResponsesClient implements ProviderWireCodec
{
    /** @var list<string> */
    private const array ALLOWED_EFFORTS = ['none', 'minimal', 'low', 'medium', 'high', 'xhigh', 'max'];

    /** @var list<string> */
    private const array ALLOWED_SERVICE_TIERS = ['auto', 'default', 'flex', 'priority', 'scale'];

    public static function isAllowedEffort(string $model, string $effort): bool
    {
        if (! in_array($effort, self::ALLOWED_EFFORTS, true)) {
            return false;
        }

        $name = strtolower($model);
        if ($effort === 'minimal' && ($name === 'gpt-6-luna' || str_starts_with($name, 'gpt-6-luna-'))) {
            return false;
        }

        return $effort !== 'none' || self::supportsEffortNone($model);
    }

    public static function supportsEffortNone(string $model): bool
    {
        $normalized = strtolower($model);
        foreach (['gpt-6.2-sol', 'gpt-6.1-sol', 'gpt-6.2-astra', 'o1', 'o3', 'o4'] as $reasoningOnlyPrefix) {
            if ($normalized === $reasoningOnlyPrefix || str_starts_with($normalized, $reasoningOnlyPrefix.'-')) {
                return false;
            }
        }

        return true;
    }

    public function __construct(
        private string $origin = 'https://api.openai.com',
        private WireOptions $wireOptions = new WireOptions,
    ) {}

    public static function resolvePlannedCacheTtl(
        int $expectedPrefixReuses = 1,
        ?string $requestedCacheTtl = null,
        ?string $snapshotPlannedCacheTtl = null,
    ): string {
        if ($expectedPrefixReuses < 1 || ! in_array($requestedCacheTtl, [null, 'none', '30m', '12h'], true)
            || ($expectedPrefixReuses >= 2 && $requestedCacheTtl === 'none')) {
            throw new InvalidArgumentException('Invalid expected_prefix_reuses or prompt_cache_ttl.');
        }
        $ttl = $expectedPrefixReuses === 1 ? 'none' : ($requestedCacheTtl ?? '30m');
        if ($snapshotPlannedCacheTtl !== null && $ttl !== $snapshotPlannedCacheTtl) {
            throw new InvalidArgumentException('OpenAI plannedCacheTtl differs from the pricing reservation.');
        }

        return $ttl;
    }

    #[Override]
    public function compileGeneration(ProviderOperationPlan $plan, string $origin): ProviderWireRequest
    {
        return $this->compile($plan, $origin, OperationPurpose::Generate);
    }

    public function compileInputTokenCount(ProviderOperationPlan $plan, string $origin = ''): ProviderWireRequest
    {
        return $this->compile($plan, $origin, OperationPurpose::InputTokenCount);
    }

    private function compile(ProviderOperationPlan $plan, string $origin, OperationPurpose $purpose): ProviderWireRequest
    {
        $resolvedOrigin = rtrim($origin !== '' ? $origin : $this->origin, '/');
        $context = $plan->context;
        $input = $plan->generation;
        if ($plan->identity->purpose !== $purpose || $input === null || LlmModel::isBannedModelKey($context->model)) {
            throw new InvalidArgumentException($purpose === OperationPurpose::InputTokenCount
                ? 'Unsupported OpenAI Responses input_tokens operation.'
                : 'Unsupported OpenAI Responses operation or model.');
        }
        if (($context->options['background'] ?? false) !== false) {
            throw new InvalidArgumentException('Unsupported background processing.');
        }
        if (($context->options['file_detail'] ?? 'high') !== 'high') {
            throw new InvalidArgumentException('Unsupported file_detail: low resolution is not permitted.');
        }

        $reuses = $context->options['expected_prefix_reuses'] ?? 1;
        $requested = $context->options['prompt_cache_ttl'] ?? null;
        if (! is_int($reuses) || ($requested !== null && ! is_string($requested))) {
            throw new InvalidArgumentException('Invalid expected_prefix_reuses or prompt_cache_ttl.');
        }
        $ttl = self::resolvePlannedCacheTtl($reuses, $requested, $plan->pricing->plannedCacheTtl);
        $cache = ['mode' => 'explicit'];
        $developer = ['type' => 'input_text', 'text' => $input->system->content];
        if ($ttl !== 'none') {
            if ($input->capabilities?->promptCacheBreakpoints !== true || $input->system->content === '') {
                throw new InvalidArgumentException('Missing prompt_cache_breakpoint capability or developer prompt.');
            }
            $input->capabilities->assertContext($context, 'responses');
            if (! in_array($ttl, $input->capabilities->promptCacheTtls, true)) {
                throw new InvalidArgumentException('Requested cache lifetime is not supported.');
            }
            $cache['ttl'] = $ttl;
            $developer['prompt_cache_breakpoint'] = $cache;
        }

        $messages = [];
        if ($input->system->content !== '') {
            $messages[] = ['role' => 'developer', 'content' => [$developer]];
        }
        $messages[] = ['role' => 'user', 'content' => $this->userContent($plan)];
        $schemaName = is_string($context->options['schema_name'] ?? null) && $context->options['schema_name'] !== ''
            ? $context->options['schema_name']
            : 'response_schema';
        $strictSchema = (bool) ($context->options['strict_schema'] ?? true);
        $definition = $input->schema->definition;
        if ($strictSchema && $definition !== []) {
            $definition = (new OpenAiStrictSchemaCompiler)->strictify($definition);
        }
        $payload = [
            'model' => $context->model,
            'input' => $messages,
            'text' => [
                'format' => [
                    'type' => 'json_schema',
                    'name' => $schemaName,
                    'strict' => $strictSchema,
                    'schema' => $definition === [] ? new stdClass : $definition,
                ],
            ],
        ];

        $effort = $context->thinking['effort'] ?? $context->thinking['level'] ?? null;
        if ($effort !== null) {
            if (! is_string($effort) || ! self::isAllowedEffort($context->model, $effort)) {
                throw new InvalidArgumentException('Invalid effort or unsupported effort none for this model.');
            }
            $payload['reasoning'] = ['effort' => $effort];
        }
        $serviceTier = self::assertServiceTierMatchesPricing(
            $context->options['service_tier'] ?? null,
            $plan->pricing->serviceTier,
        );

        $path = '/v1/responses';
        if ($purpose === OperationPurpose::InputTokenCount) {
            $path .= '/input_tokens';
        } else {
            $payload['store'] = false;
            $payload['prompt_cache_options'] = $cache;
            if ($serviceTier !== null) {
                $payload['service_tier'] = $serviceTier;
            }
            $maxTokens = $context->options['max_output_tokens'] ?? null;
            if (is_int($maxTokens) && $maxTokens > 0) {
                $payload['max_output_tokens'] = $maxTokens;
            }
            if (($context->options['include_encrypted_reasoning'] ?? false) === true) {
                $payload['include'] = ['reasoning.encrypted_content'];
            }
            if ($effort === null || $effort === 'none') {
                foreach (['temperature', 'top_p'] as $key) {
                    $value = $context->options[$key] ?? null;
                    if (is_int($value) || (is_string($value) && is_numeric($value))) {
                        $payload[$key] = is_int($value) ? $value : (float) $value;
                    }
                }
            }
        }

        return new ProviderWireRequest(
            operation: $plan,
            method: 'POST',
            endpoint: $resolvedOrigin.$path,
            allowedOrigin: $resolvedOrigin,
            body: $payload,
            contentType: 'application/json',
            headers: $this->passthroughHeaders($context->options),
            capabilities: $input->capabilities,
            authScheme: AuthHeaderScheme::Bearer,
            wireOptions: $this->wireOptions,
        );
    }

    /** @return list<array<string, string>> */
    private function userContent(ProviderOperationPlan $plan): array
    {
        $input = $plan->generation ?? throw new InvalidArgumentException('Missing generation input.');
        $bytes = 0;
        $parts = [];
        if ($input->files !== [] && $input->capabilities !== null) {
            $input->capabilities->assertContext($plan->context, 'responses');
            if (! $input->capabilities->files) {
                throw new OperationDenied('files_unsupported');
            }
        }
        foreach ($input->files as $file) {
            $file->key->assertContext($plan->context);
            if ($file->key->context->model !== $plan->context->model || ! $file->usable()) {
                throw new OperationDenied('file_context_mismatch');
            }
            $bytes += $file->fileSizeBytes ?? throw new InvalidArgumentException('Missing fileSizeBytes.');
            if ($bytes > InlineFileAttachment::MAX_DECODED_BYTES) {
                throw new InvalidArgumentException('Combined attachments exceed 50 MiB.');
            }
            if (! str_starts_with($file->uri, 'openai://files/')) {
                throw new OperationDenied('file_context_mismatch');
            }
            $fileId = substr($file->uri, strlen('openai://files/'));
            $parts[] = ['type' => 'input_file', 'file_id' => $fileId, 'detail' => 'high'];
        }
        foreach ($input->inlineFiles as $attachment) {
            $bytes += $attachment->decodedBytes;
            if ($bytes > InlineFileAttachment::MAX_DECODED_BYTES) {
                throw new InvalidArgumentException('Combined attachments exceed 50 MiB.');
            }
            $parts[] = str_starts_with($attachment->mimeType, 'image/')
                ? ['type' => 'input_image', 'image_url' => $attachment->dataUri(), 'detail' => $attachment->detail]
                : ['type' => 'input_file', 'filename' => $attachment->filename, 'file_data' => $attachment->dataUri(), 'detail' => $attachment->detail];
        }
        $parts[] = ['type' => 'input_text', 'text' => $input->user];

        return $parts;
    }

    #[Override]
    public function decodeGeneration(VerifiedReceipt $receipt): GenerationResponse
    {
        return $this->decode($receipt->body);
    }

    public function decode(string $body): GenerationResponse
    {
        try {
            $decoded = json_decode($body, associative: true, depth: 64, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return new GenerationResponse('', 'UNSUPPORTED', true);
        }

        if (! is_array($decoded)) {
            return new GenerationResponse('', 'UNSUPPORTED', true);
        }

        if (isset($decoded['choices']) && ! isset($decoded['output'])) {
            return (new OpenAiChatCompletionsClient($this->origin, $this->wireOptions))->decode($body);
        }
        if (($decoded['status'] ?? null) === 'incomplete') {
            $details = $decoded['incomplete_details'] ?? null;

            return match (is_array($details) ? ($details['reason'] ?? null) : null) {
                'max_output_tokens', 'max_tokens' => new GenerationResponse('', 'MAX_TOKENS'),
                'content_filter' => new GenerationResponse('', 'SAFETY'),
                default => new GenerationResponse('', 'UNSUPPORTED', true),
            };
        }
        if (($decoded['status'] ?? null) !== 'completed') {
            return new GenerationResponse('', 'UNSUPPORTED', true);
        }

        $textParts = [];
        $outputs = $decoded['output'] ?? [];
        if (is_array($outputs)) {
            foreach ($outputs as $item) {
                if (is_array($item) && ($item['type'] ?? null) === 'reasoning') {
                    continue;
                }
                if (! is_array($item) || ($item['type'] ?? null) !== 'message' || ($item['status'] ?? 'completed') !== 'completed') {
                    return new GenerationResponse('', 'UNSUPPORTED', true);
                }
                $contents = $item['content'] ?? [];
                if (! is_array($contents)) {
                    return new GenerationResponse('', 'UNSUPPORTED', true);
                }
                foreach ($contents as $part) {
                    if (! is_array($part)) {
                        return new GenerationResponse('', 'UNSUPPORTED', true);
                    }
                    if (($part['type'] ?? null) === 'refusal' && is_string($part['refusal'] ?? null)) {
                        return new GenerationResponse('', 'REFUSAL');
                    }
                    if (($part['type'] ?? null) !== 'output_text' || ! is_string($part['text'] ?? null)) {
                        return new GenerationResponse('', 'UNSUPPORTED', true);
                    }
                    $textParts[] = $part['text'];
                }
            }
        }

        if ($textParts === [] && is_string($decoded['output_text'] ?? null)) {
            $textParts[] = $decoded['output_text'];
        }

        return $textParts === []
            ? new GenerationResponse('', 'UNSUPPORTED', true)
            : new GenerationResponse(implode('', $textParts), 'STOP');
    }

    #[Override]
    public function isUncachedGenerationBody(string $body): bool
    {
        try {
            $decoded = json_decode($body, associative: true, depth: 64, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return false;
        }
        if (! is_array($decoded) || ! is_array($decoded['input'] ?? null)) {
            return false;
        }
        foreach ($decoded['input'] as $message) {
            if (! is_array($message) || ! is_array($message['content'] ?? null)) {
                return false;
            }
            foreach ($message['content'] as $part) {
                if (is_array($part) && isset($part['prompt_cache_breakpoint'])) {
                    return false;
                }
            }
        }

        return true;
    }

    private static function assertServiceTierMatchesPricing(mixed $requestedTier, ?string $snapshotServiceTier): ?string
    {
        if ($requestedTier !== null && (! is_string($requestedTier) || ! in_array($requestedTier, self::ALLOWED_SERVICE_TIERS, true))) {
            throw new InvalidArgumentException('Unsupported OpenAI service_tier.');
        }

        if ($snapshotServiceTier === 'batch') {
            if ($requestedTier !== null) {
                throw new InvalidArgumentException('OpenAI service_tier differs from the pricing reservation.');
            }

            return null;
        }

        $expectedWireTier = match ($snapshotServiceTier) {
            null, 'standard' => 'default',
            'auto', 'default', 'flex', 'priority', 'scale' => $snapshotServiceTier,
            default => throw new InvalidArgumentException('OpenAI service_tier differs from the pricing reservation.'),
        };

        $effectiveRequested = $requestedTier ?? 'default';
        if ($effectiveRequested !== $expectedWireTier) {
            throw new InvalidArgumentException('OpenAI service_tier differs from the pricing reservation.');
        }

        return $requestedTier;
    }

    /**
     * @param  array<string, bool|int|string|null>  $options
     * @return array<string, string>
     */
    private function passthroughHeaders(array $options): array
    {
        $headers = [];
        foreach (['openai_organization' => 'OpenAI-Organization', 'openai_project' => 'OpenAI-Project'] as $optionKey => $headerName) {
            $val = $options[$optionKey] ?? null;
            if (is_string($val) && $val !== '') {
                $headers[$headerName] = $val;
            }
        }

        return $headers;
    }
}
