<?php

declare(strict_types=1);

namespace ControLlm\Application\Providers;

use ControLlm\Application\Execution\ProviderOperationPlan;
use ControLlm\Application\Execution\ProviderWireRequest;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Configuration\WireOptions;
use ControLlm\Contracts\Providers\ProviderWireCodec;
use ControLlm\Domain\Dto\Cache\ProviderFileAsset;
use ControLlm\Domain\Dto\Requests\GenerationResponse;
use ControLlm\Domain\Dto\Requests\VerifiedReceipt;
use ControLlm\Domain\Enums\AuthHeaderScheme;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Errors\OperationDenied;
use ControLlm\Infrastructure\Eloquent\LlmModel;
use InvalidArgumentException;
use JsonException;
use Override;
use Packman\Attributes\Api;

/**
 * Pure wire codec for Google Gemini 4 Interactions API (`POST /v1/interactions`).
 */
#[Api(since: '1.0')]
final readonly class GeminiInteractionsClient implements ProviderWireCodec
{
    private const string DEFAULT_ORIGIN = 'https://generativelanguage.googleapis.com';

    private const array ALLOWED_OPTIONS = [
        'max_output_tokens',
        'temperature',
        'top_p',
        'top_k',
        'api_surface',
        'previous_interaction_id',
    ];

    private const array ALLOWED_THINKING_LEVELS = ['low', 'medium', 'high', 'xhigh'];

    private const array ALLOWED_CONTENT_LAYERS = ['page_image', 'page_text'];

    private const array ALLOWED_RESOLUTIONS = ['low', 'medium', 'high'];

    public function __construct(
        private string $origin = 'https://generativelanguage.googleapis.com',
        private WireOptions $wireOptions = new WireOptions,
    ) {}

    #[Override]
    public function compileGeneration(ProviderOperationPlan $plan, string $origin, ?string $previousInteractionId = null): ProviderWireRequest
    {
        $fallbackOrigin = $this->origin !== '' ? $this->origin : self::DEFAULT_ORIGIN;
        $resolvedOrigin = rtrim($origin !== '' ? $origin : $fallbackOrigin, '/');
        [$max, $generationConfig] = $this->validateAndBuildConfig($plan);
        $context = $plan->context;
        $input = $plan->generation;
        if ($input === null) {
            throw new InvalidArgumentException('Unsupported pinned Gemini Interactions operation/options.');
        }

        $effectivePreviousId = $this->resolvePreviousInteractionId($previousInteractionId, $context->options['previous_interaction_id'] ?? null);

        $parts = [];
        if ($input->files !== [] && $effectivePreviousId === null) {
            $capabilities = $input->capabilities ?? throw new OperationDenied('capability_configuration_hold');
            $capabilities->assertContext($context, 'interactions');
            if (! $capabilities->files) {
                throw new OperationDenied('files_unsupported');
            }
            foreach ($input->files as $file) {
                $this->assertOwnedActiveFile($file, $plan);
                $parts[] = [
                    'type' => 'document',
                    'uri' => $file->uri,
                    'mime_type' => $file->key->mime,
                ];
            }
        } elseif ($input->capabilities !== null) {
            $input->capabilities->assertContext($context, 'interactions');
        }

        $parts[] = [
            'type' => 'text',
            'text' => $input->user,
        ];

        $payload = [
            'model' => $context->model,
            ...($effectivePreviousId !== null ? ['previous_interaction_id' => $effectivePreviousId] : []),
            'system_instruction' => $input->system->content,
            'input' => $parts,
            'generation_config' => $generationConfig,
            'response_format' => [
                'type' => 'text',
                'mime_type' => 'application/json',
                'schema' => $input->schema->definition,
            ],
        ];

        return new ProviderWireRequest(
            operation: $plan,
            method: 'POST',
            endpoint: $resolvedOrigin.'/v1/interactions',
            allowedOrigin: $resolvedOrigin,
            body: CanonicalJson::encode($payload),
            capabilities: $input->capabilities,
            authScheme: AuthHeaderScheme::XGoogApiKey,
            wireOptions: $this->wireOptions,
        );
    }

    public function compileContinuation(ProviderOperationPlan $plan, string $previousInteractionId, string $origin = ''): ProviderWireRequest
    {
        return $this->compileGeneration($plan, $origin, $previousInteractionId);
    }

    /** @param array<array-key, string> $contentLayers */
    public function compilePageSlice(
        ProviderOperationPlan $plan,
        ProviderFileAsset|string $file,
        int $startPage,
        int $endPage,
        array $contentLayers = ['page_image', 'page_text'],
        string $resolution = 'high',
        string $mimeType = 'application/pdf',
        ?string $previousInteractionId = null,
    ): ProviderWireRequest {
        [$max, $generationConfig] = $this->validateAndBuildConfig($plan);
        $context = $plan->context;
        $input = $plan->generation;
        if ($input === null) {
            throw new InvalidArgumentException('Unsupported pinned Gemini Interactions operation/options.');
        }

        $capabilities = $input->capabilities ?? throw new OperationDenied('capability_configuration_hold');
        $capabilities->assertContext($context, 'interactions');
        if (! $capabilities->files) {
            throw new OperationDenied('files_unsupported');
        }

        if ($input->files === []) {
            throw new OperationDenied('file_asset_unavailable');
        }

        $requestedUri = $file instanceof ProviderFileAsset ? $file->uri : $file;
        $matchedAsset = null;
        foreach ($input->files as $asset) {
            $this->assertOwnedActiveFile($asset, $plan);
            if ($asset->uri === $requestedUri && (! ($file instanceof ProviderFileAsset) || ($asset->key->hash === $file->key->hash && $asset->state === $file->state && $asset->expiresAt === $file->expiresAt && $asset->fileSizeBytes === $file->fileSizeBytes))) {
                $matchedAsset = $asset;
            }
        }

        if ($file instanceof ProviderFileAsset) {
            $this->assertOwnedActiveFile($file, $plan);
        }

        if (! $matchedAsset instanceof ProviderFileAsset) {
            throw new OperationDenied('file_asset_unavailable');
        }

        if ($startPage < 1 || $endPage < $startPage) {
            throw new InvalidArgumentException('Invalid Interactions page_options range: require 1 <= startPage <= endPage.');
        }
        if ($contentLayers === [] || ! array_is_list($contentLayers)) {
            throw new InvalidArgumentException('Interactions page_options requires non-empty content_layers.');
        }
        foreach ($contentLayers as $layer) {
            if (! in_array($layer, self::ALLOWED_CONTENT_LAYERS, true)) {
                throw new InvalidArgumentException("Unsupported Interactions content_layer '{$layer}'.");
            }
        }
        if (! in_array($resolution, self::ALLOWED_RESOLUTIONS, true)) {
            throw new InvalidArgumentException("Unsupported Interactions document resolution '{$resolution}'.");
        }
        if (preg_match('~^[a-z0-9.+-]+/[a-z0-9.+-]+$~D', $mimeType) !== 1 || $matchedAsset->key->mime !== $mimeType) {
            throw new InvalidArgumentException('Invalid Interactions document mimeType.');
        }

        $effectivePreviousId = $this->resolvePreviousInteractionId($previousInteractionId, $context->options['previous_interaction_id'] ?? null);

        $payload = [
            'model' => $context->model,
            ...($effectivePreviousId !== null ? ['previous_interaction_id' => $effectivePreviousId] : []),
            'system_instruction' => $input->system->content,
            'input' => [
                [
                    'type' => 'document',
                    'uri' => $matchedAsset->uri,
                    'mime_type' => $mimeType,
                    'resolution' => $resolution,
                    'processing' => [
                        'type' => 'static',
                        'page_options' => [
                            'start_page' => $startPage,
                            'end_page' => $endPage,
                            'content_layers' => array_values(array_unique($contentLayers)),
                        ],
                    ],
                ],
                [
                    'type' => 'text',
                    'text' => $input->user,
                ],
            ],
            'generation_config' => $generationConfig,
            'response_format' => [
                'type' => 'text',
                'mime_type' => 'application/json',
                'schema' => $input->schema->definition,
            ],
        ];

        $resolvedOrigin = rtrim($this->origin !== '' ? $this->origin : self::DEFAULT_ORIGIN, '/');

        return new ProviderWireRequest(
            operation: $plan,
            method: 'POST',
            endpoint: $resolvedOrigin.'/v1/interactions',
            allowedOrigin: $resolvedOrigin,
            body: CanonicalJson::encode($payload),
            capabilities: $input->capabilities,
            authScheme: AuthHeaderScheme::XGoogApiKey,
            wireOptions: $this->wireOptions,
        );
    }

    #[Override]
    public function decodeGeneration(VerifiedReceipt $receipt): GenerationResponse
    {
        return $this->decode($receipt->body);
    }

    #[Override]
    public function isUncachedGenerationBody(string $body): bool
    {
        try {
            $decoded = json_decode($body, associative: true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return false;
        }

        return is_array($decoded)
            && ! array_key_exists('cachedContent', $decoded)
            && ! array_key_exists('cached_content', $decoded);
    }

    public function decode(string $body): GenerationResponse
    {
        $value = json_decode($body, associative: true, depth: 64, flags: JSON_THROW_ON_ERROR);
        if (! is_array($value)) {
            return new GenerationResponse('', 'UNSUPPORTED', true);
        }

        $interactionId = is_string($value['id'] ?? null) && $value['id'] !== ''
            ? $value['id']
            : (is_string($value['interaction_id'] ?? null) && $value['interaction_id'] !== '' ? $value['interaction_id'] : null);

        $status = $value['status'] ?? null;
        if ($status === 'incomplete') {
            $incompleteDetails = is_array($value['incomplete_details'] ?? null) ? $value['incomplete_details'] : [];
            $reasonRaw = $value['incomplete_reason'] ?? ($incompleteDetails['reason'] ?? null);
            $reason = match ($reasonRaw) {
                'max_tokens', 'max_output_tokens', 'MAX_TOKENS' => 'MAX_TOKENS',
                'safety', 'content_filter', 'SAFETY' => 'SAFETY',
                default => 'UNSUPPORTED',
            };

            return new GenerationResponse('', $reason, $reason === 'UNSUPPORTED', $interactionId);
        }

        if ($status !== 'completed') {
            return new GenerationResponse('', 'UNSUPPORTED', true, $interactionId);
        }

        $outputs = $value['outputs'] ?? null;
        if (! is_array($outputs) || ! array_is_list($outputs)) {
            return new GenerationResponse('', 'UNSUPPORTED', true, $interactionId);
        }

        $text = '';
        foreach ($outputs as $output) {
            if (! is_array($output)) {
                return new GenerationResponse('', 'UNSUPPORTED', true, $interactionId);
            }
            $type = $output['type'] ?? null;
            if ($type === 'thought') {
                continue;
            }
            if ($type === 'refusal') {
                return new GenerationResponse('', 'REFUSAL', false, $interactionId);
            }
            if ($type === 'text') {
                if (! is_string($output['text'] ?? null)) {
                    return new GenerationResponse('', 'UNSUPPORTED', true, $interactionId);
                }
                $text .= $output['text'];
            } else {
                return new GenerationResponse('', 'UNSUPPORTED', true, $interactionId);
            }
        }

        return new GenerationResponse($text, 'STOP', false, $interactionId);
    }

    /**
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function validateAndBuildConfig(ProviderOperationPlan $plan): array
    {
        $context = $plan->context;
        $input = $plan->generation;

        if ($plan->identity->purpose !== OperationPurpose::Generate || $input === null
            || $context->apiVersion !== 'v1'
            || preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._-]*$/D', $context->model) !== 1
            || array_diff(array_keys($context->options), self::ALLOWED_OPTIONS) !== []
            || array_diff(array_keys($context->thinking), ['level', 'effort']) !== []) {
            throw new InvalidArgumentException('Unsupported pinned Gemini Interactions operation/options.');
        }

        $apiSurface = $context->options['api_surface'] ?? null;
        if ($apiSurface !== 'interactions') {
            throw new InvalidArgumentException('Gemini Interactions API requires explicit context.options.api_surface="interactions".');
        }

        LlmModel::assertAllowedModelKey($context->model);

        $max = $context->options['max_output_tokens'] ?? null;
        if (! is_int($max) || $max < 1) {
            throw new InvalidArgumentException('Invalid pinned Gemini Interactions max_output_tokens.');
        }

        $temperature = $context->options['temperature'] ?? null;
        $topP = $context->options['top_p'] ?? null;
        $topK = $context->options['top_k'] ?? null;

        if ($temperature !== null && ! self::isValidDecimalInRange($temperature, '0', '2')) {
            throw new InvalidArgumentException('Invalid pinned Gemini Interactions sampling bounds.');
        }
        if ($topP !== null && ! self::isValidDecimalInRange($topP, '0', '1')) {
            throw new InvalidArgumentException('Invalid pinned Gemini Interactions sampling bounds.');
        }
        if ($topK !== null && (! is_int($topK) || $topK < 1)) {
            throw new InvalidArgumentException('Invalid pinned Gemini Interactions sampling bounds.');
        }

        $rawLevel = $context->thinking['level'] ?? $context->thinking['effort'] ?? null;
        $generationConfig = [
            'max_output_tokens' => $max,
        ];

        if ($rawLevel !== null) {
            if (! is_string($rawLevel)) {
                throw new InvalidArgumentException('Invalid pinned Gemini Interactions thinking_level.');
            }
            $normalizedLevel = strtolower($rawLevel);
            if (! in_array($normalizedLevel, self::ALLOWED_THINKING_LEVELS, true)) {
                throw new InvalidArgumentException("Invalid Gemini Interactions thinking_level '{$rawLevel}'.");
            }
            $generationConfig['thinking_level'] = $normalizedLevel;
            $generationConfig['thinking_summaries'] = 'none';
        }

        return [$max, $generationConfig];
    }

    /**
     * Validates a strict non-negative decimal (rejecting exponent notation) and compares with full scale.
     *
     * @param  numeric-string  $min
     * @param  numeric-string  $max
     */
    private static function isValidDecimalInRange(mixed $value, string $min, string $max): bool
    {
        if (! is_int($value) && ! is_string($value)) {
            return false;
        }
        $raw = (string) $value;
        if (preg_match('/^\d+(?:\.\d+)?$/D', $raw) !== 1 || ! is_numeric($raw)) {
            return false;
        }
        $dotPos = strpos($raw, '.');
        $scale = $dotPos === false ? 0 : strlen($raw) - $dotPos - 1;
        if ($scale > 18) {
            return false;
        }

        return bccomp($raw, $min, $scale) >= 0 && bccomp($raw, $max, $scale) <= 0;
    }

    private function assertOwnedActiveFile(ProviderFileAsset $file, ProviderOperationPlan $plan): void
    {
        $file->key->assertContext($plan->context);
        if (! $file->usable() || preg_match('~^https://generativelanguage\.googleapis\.com/v1(?:beta)?/files/[a-z0-9-]+$~D', $file->uri) !== 1) {
            throw new OperationDenied('file_asset_unavailable');
        }
    }

    private function resolvePreviousInteractionId(?string $explicit, bool|int|string|null $option): ?string
    {
        if ($explicit !== null && $option !== null && $explicit !== $option) {
            throw new InvalidArgumentException('Contradictory previous_interaction_id values.');
        }
        $candidate = $explicit ?? $option;
        if ($candidate === null) {
            return null;
        }
        if (! is_string($candidate) || $candidate === '' || strlen($candidate) > 256 || preg_match('/^[a-zA-Z0-9._:-]+$/D', $candidate) !== 1) {
            throw new InvalidArgumentException('Invalid Gemini Interactions previous_interaction_id.');
        }

        return $candidate;
    }
}
