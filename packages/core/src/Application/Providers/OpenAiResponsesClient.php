<?php

declare(strict_types=1);

namespace ControLlm\Application\Providers;

use ControLlm\Application\Execution\ProviderOperationPlan;
use ControLlm\Application\Execution\ProviderWireRequest;
use ControLlm\Configuration\WireOptions;
use ControLlm\Contracts\Providers\ProviderWireCodec;
use ControLlm\Domain\Dto\Requests\GenerationResponse;
use ControLlm\Domain\Dto\Requests\VerifiedReceipt;
use ControLlm\Domain\Enums\AuthHeaderScheme;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Errors\OperationDenied;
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
    private const array VALID_EFFORT_LEVELS = ['minimal', 'low', 'medium', 'high', 'xhigh'];

    /** @var list<string> */
    private const array ALLOWED_EFFORTS = ['none', 'low', 'medium', 'high', 'xhigh', 'max'];

    public static function isAllowedEffort(string $model, string $effort): bool
    {
        if (! in_array($effort, self::ALLOWED_EFFORTS, true)) {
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

    #[Override]
    public function compileGeneration(ProviderOperationPlan $plan, string $origin): ProviderWireRequest
    {
        $resolvedOrigin = rtrim($origin !== '' ? $origin : $this->origin, '/');
        $context = $plan->context;
        $input = $plan->generation;
        if ($plan->identity->purpose !== OperationPurpose::Generate || $input === null) {
            throw new InvalidArgumentException('Unsupported OpenAI Responses generation operation.');
        }

        $contentParts = [];
        foreach ($input->files as $file) {
            if ($file->key->context->provider !== $context->provider || $file->key->context->model !== $context->model) {
                throw new OperationDenied('file_context_mismatch');
            }
            $fileId = str_starts_with($file->uri, 'openai://files/')
                ? substr($file->uri, strlen('openai://files/'))
                : $file->uri;
            $contentParts[] = [
                'type' => 'input_file',
                'file_id' => $fileId,
            ];
        }
        foreach ($input->inlineFiles as $attachment) {
            if (str_starts_with($attachment->mimeType, 'image/')) {
                $contentParts[] = [
                    'type' => 'input_image',
                    'image_url' => 'data:'.$attachment->mimeType.';base64,'.$attachment->base64Data,
                ];
            } else {
                $contentParts[] = [
                    'type' => 'input_file',
                    'filename' => 'attachment.bin',
                    'file_data' => 'data:'.$attachment->mimeType.';base64,'.$attachment->base64Data,
                ];
            }
        }
        $contentParts[] = [
            'type' => 'input_text',
            'text' => $input->user,
        ];

        $schemaName = is_string($context->options['schema_name'] ?? null) && $context->options['schema_name'] !== ''
            ? $context->options['schema_name']
            : 'response_schema';
        $strictSchema = (bool) ($context->options['strict_schema'] ?? true);

        $payload = [
            'model' => $context->model,
            'input' => [[
                'role' => 'user',
                'content' => $contentParts,
            ]],
            'text' => [
                'format' => [
                    'type' => 'json_schema',
                    'name' => $schemaName,
                    'strict' => $strictSchema,
                    'schema' => $input->schema->definition === [] ? new stdClass : $input->schema->definition,
                ],
            ],
            'store' => false,
        ];

        if ($input->system->content !== '') {
            $payload['instructions'] = $input->system->content;
        }

        $maxTokens = $context->options['max_output_tokens'] ?? null;
        if (is_int($maxTokens) && $maxTokens > 0) {
            $payload['max_output_tokens'] = $maxTokens;
        }
        if (isset($context->options['temperature']) && is_int($context->options['temperature'])) {
            $payload['temperature'] = $context->options['temperature'];
        }
        if (isset($context->options['top_p']) && is_int($context->options['top_p'])) {
            $payload['top_p'] = $context->options['top_p'];
        }

        $effort = $context->thinking['effort'] ?? null;
        if (is_string($effort) && $effort !== '' && $effort !== 'none'
            && in_array($effort, self::VALID_EFFORT_LEVELS, true)) {
            $payload['reasoning'] = ['effort' => $effort];
        }

        return new ProviderWireRequest(
            operation: $plan,
            method: 'POST',
            endpoint: $resolvedOrigin.'/v1/responses',
            allowedOrigin: $resolvedOrigin,
            body: $payload,
            contentType: 'application/json',
            headers: $this->passthroughHeaders($context->options),
            authScheme: AuthHeaderScheme::Bearer,
            wireOptions: $this->wireOptions,
        );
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

        $textParts = [];
        $outputs = $decoded['output'] ?? [];
        if (is_array($outputs)) {
            foreach ($outputs as $item) {
                if (! is_array($item) || ($item['type'] ?? null) !== 'message') {
                    continue;
                }
                $contents = $item['content'] ?? [];
                if (! is_array($contents)) {
                    continue;
                }
                foreach ($contents as $part) {
                    if (! is_array($part)) {
                        continue;
                    }
                    if (($part['type'] ?? null) === 'refusal' && is_string($part['refusal'] ?? null)) {
                        return new GenerationResponse('', 'REFUSAL');
                    }
                    if (($part['type'] ?? null) === 'output_text' && is_string($part['text'] ?? null)) {
                        $textParts[] = $part['text'];
                    }
                }
            }
        }

        if ($textParts === [] && is_string($decoded['output_text'] ?? null)) {
            $textParts[] = $decoded['output_text'];
        }

        $status = $decoded['status'] ?? null;
        $incompleteReason = is_array($decoded['incomplete_details'] ?? null)
            ? ($decoded['incomplete_details']['reason'] ?? null)
            : null;

        $finishReason = match ($status) {
            'completed' => 'STOP',
            'incomplete' => $incompleteReason === 'max_output_tokens' ? 'MAX_TOKENS' : 'UNSUPPORTED',
            'failed', 'cancelled' => 'UNSUPPORTED',
            default => 'UNSUPPORTED',
        };

        return new GenerationResponse(implode('', $textParts), $finishReason, $finishReason === 'UNSUPPORTED');
    }

    #[Override]
    public function isUncachedGenerationBody(string $body): bool
    {
        return true;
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
