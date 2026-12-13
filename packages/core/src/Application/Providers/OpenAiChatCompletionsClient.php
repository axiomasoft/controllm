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
use InvalidArgumentException;
use JsonException;
use Override;
use Packman\Attributes\Api;
use stdClass;

/**
 * Pure REST codec for OpenAI-compatible Chat Completions API (`POST /v1/chat/completions`).
 */
#[Api(since: '1.0')]
final readonly class OpenAiChatCompletionsClient implements ProviderWireCodec
{
    /** @var list<string> */
    private const array ALLOWED_SERVICE_TIERS = ['auto', 'default', 'flex', 'priority', 'scale'];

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
            throw new InvalidArgumentException('Unsupported OpenAI Chat Completions generation operation.');
        }

        if ($input->files !== []) {
            throw new OperationDenied('chat_completions_remote_files_unsupported');
        }

        $userContent = $input->inlineFiles === []
            ? $input->user
            : $this->buildMultimodalUserContent($input->user, $input->inlineFiles);

        $messages = [];
        if ($input->system->content !== '') {
            $messages[] = ['role' => 'system', 'content' => $input->system->content];
        }
        $messages[] = ['role' => 'user', 'content' => $userContent];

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
            'messages' => $messages,
            'response_format' => [
                'type' => 'json_schema',
                'json_schema' => [
                    'name' => $schemaName,
                    'strict' => $strictSchema,
                    'schema' => $definition === [] ? new stdClass : $definition,
                ],
            ],
        ];

        $serviceTier = self::assertServiceTierMatchesPricing(
            $context->options['service_tier'] ?? null,
            $plan->pricing->serviceTier,
        );
        if ($serviceTier !== null) {
            $payload['service_tier'] = $serviceTier;
        }

        $maxTokens = $context->options['max_output_tokens'] ?? null;
        if (is_int($maxTokens) && $maxTokens > 0) {
            $payload['max_completion_tokens'] = $maxTokens;
        }
        $effort = $context->thinking['effort'] ?? $context->thinking['level'] ?? null;
        if ($effort !== null) {
            if (! is_string($effort) || ! OpenAiResponsesClient::isAllowedEffort($context->model, $effort)) {
                throw new InvalidArgumentException('Unsupported OpenAI Chat Completions reasoning effort.');
            }
            $payload['reasoning_effort'] = $effort;
        }
        if ($effort === null || $effort === 'none') {
            foreach (['temperature', 'top_p'] as $key) {
                $value = $context->options[$key] ?? null;
                if (is_int($value) || (is_string($value) && is_numeric($value))) {
                    $payload[$key] = is_int($value) ? $value : (float) $value;
                }
            }
        }

        return new ProviderWireRequest(
            operation: $plan,
            method: 'POST',
            endpoint: $resolvedOrigin.'/v1/chat/completions',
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
        // Preserve the receipt fragment for diagnostics. MAX_TOKENS still requires a split.
        return $this->decodePayload($receipt->body, preservePartial: true);
    }

    public function decode(string $body): GenerationResponse
    {
        return $this->decodePayload($body, preservePartial: false);
    }

    private function decodePayload(string $body, bool $preservePartial): GenerationResponse
    {
        try {
            $decoded = json_decode($body, associative: true, depth: 64, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return new GenerationResponse('', 'UNSUPPORTED', true);
        }

        if (! is_array($decoded)) {
            return new GenerationResponse('', 'UNSUPPORTED', true);
        }

        $choices = $decoded['choices'] ?? null;
        if (! is_array($choices) || ! array_is_list($choices) || $choices === [] || ! is_array($choices[0])) {
            return new GenerationResponse('', 'UNSUPPORTED', true);
        }

        $choice = $choices[0];
        $message = is_array($choice['message'] ?? null) ? $choice['message'] : [];
        if (is_string($message['refusal'] ?? null) && $message['refusal'] !== '') {
            return new GenerationResponse('', 'REFUSAL');
        }

        if (isset($message['function_call']) || isset($message['tool_calls'])) {
            return new GenerationResponse('', 'UNSUPPORTED', true);
        }

        $finishReason = match ($choice['finish_reason'] ?? null) {
            'stop' => 'STOP',
            'length' => 'MAX_TOKENS',
            'content_filter' => 'SAFETY',
            default => 'UNSUPPORTED',
        };

        if ($finishReason !== 'STOP' && ! ($preservePartial && $finishReason === 'MAX_TOKENS')) {
            return new GenerationResponse('', $finishReason, $finishReason === 'UNSUPPORTED');
        }

        $rawContent = $message['content'] ?? '';
        $text = is_string($rawContent) ? $rawContent : '';
        if ($text === '' && is_array($rawContent)) {
            $parts = [];
            foreach ($rawContent as $item) {
                if (is_array($item) && ($item['type'] ?? null) === 'text' && is_string($item['text'] ?? null)) {
                    $parts[] = $item['text'];
                }
            }
            $text = implode('', $parts);
        }

        return $text === '' && $finishReason === 'STOP'
            ? new GenerationResponse('', 'UNSUPPORTED', true)
            : new GenerationResponse($text, $finishReason);
    }

    #[Override]
    public function isUncachedGenerationBody(string $body): bool
    {
        return true;
    }

    /**
     * @param  list<InlineFileAttachment>  $inlineFiles
     * @return list<array<string, mixed>>
     */
    private function buildMultimodalUserContent(string $userText, array $inlineFiles): array
    {
        $parts = [['type' => 'text', 'text' => $userText]];
        foreach ($inlineFiles as $attachment) {
            if (! str_starts_with($attachment->mimeType, 'image/')) {
                throw new OperationDenied('chat_completions_inline_non_image_unsupported');
            }
            $parts[] = [
                'type' => 'image_url',
                'image_url' => [
                    'url' => 'data:'.$attachment->mimeType.';base64,'.$attachment->base64Data,
                ],
            ];
        }

        return $parts;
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
