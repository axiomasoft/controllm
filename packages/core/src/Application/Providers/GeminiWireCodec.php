<?php

declare(strict_types=1);

namespace ControLlm\Application\Providers;

use ControLlm\Application\Execution\ProviderOperationPlan;
use ControLlm\Application\Execution\ProviderWireRequest;
use ControLlm\Configuration\WireOptions;
use ControLlm\Contracts\Providers\ProviderWireCodec;
use ControLlm\Domain\Dto\Requests\GenerationResponse;
use ControLlm\Domain\Dto\Requests\VerifiedReceipt;
use InvalidArgumentException;
use JsonException;
use Override;
use Packman\Attributes\Api;

/**
 * Unified Gemini wire codec routing pinned generation requests to generateContent or Interactions.
 */
#[Api(since: '1.0')]
final readonly class GeminiWireCodec implements ProviderWireCodec
{
    public function __construct(
        private WireOptions $wireOptions = new WireOptions,
    ) {}

    #[Override]
    public function compileGeneration(ProviderOperationPlan $plan, string $origin): ProviderWireRequest
    {
        $surface = $this->resolvePinnedSurface(
            $plan->context->options['api_surface'] ?? null,
            $plan->generation?->capabilities?->apiSurface,
            requireExplicitForInteractions: true,
        );

        // An empty origin means "provider default", as in the OpenAI codecs; passing '' through
        // would build a relative endpoint that ProviderWireRequest rejects.
        if ($surface === 'interactions') {
            $plan->generation?->capabilities?->assertContext($plan->context, 'interactions');
            $interactions = $origin === ''
                ? new GeminiInteractionsClient(wireOptions: $this->wireOptions)
                : new GeminiInteractionsClient($origin, $this->wireOptions);

            return $interactions->compileGeneration($plan, $origin);
        }

        $generateContent = $origin === ''
            ? new GeminiGenerateContentClient(wireOptions: $this->wireOptions)
            : new GeminiGenerateContentClient($origin, $this->wireOptions);

        return $generateContent->compile($plan);
    }

    #[Override]
    public function decodeGeneration(VerifiedReceipt $receipt): GenerationResponse
    {
        $surface = $this->resolvePinnedSurface(
            $receipt->call->context->options['api_surface'] ?? null,
            null,
            requireExplicitForInteractions: false,
        );

        return $surface === 'interactions'
            ? new GeminiInteractionsClient(wireOptions: $this->wireOptions)->decodeGeneration($receipt)
            : new GeminiGenerateContentClient(wireOptions: $this->wireOptions)->decode($receipt->body);
    }

    #[Override]
    public function isUncachedGenerationBody(string $body): bool
    {
        try {
            $decoded = json_decode($body, associative: true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return false;
        }

        return is_array($decoded) && ! array_key_exists('cachedContent', $decoded);
    }

    private function resolvePinnedSurface(
        mixed $optionSurface,
        ?string $capabilitySurface,
        bool $requireExplicitForInteractions = false,
    ): string {
        $normalizedOption = match ($optionSurface) {
            null => null,
            'generate_content', 'generateContent' => 'generate_content',
            'interactions' => 'interactions',
            default => throw new InvalidArgumentException('Unsupported pinned Gemini api_surface.'),
        };

        $normalizedCap = match ($capabilitySurface) {
            null => null,
            'generate_content', 'generateContent' => 'generate_content',
            'interactions' => 'interactions',
            default => throw new InvalidArgumentException('Unsupported Gemini capability apiSurface.'),
        };

        if ($requireExplicitForInteractions && $normalizedCap === 'interactions' && $normalizedOption !== 'interactions') {
            throw new InvalidArgumentException('Gemini Interactions API requires explicit context.options.api_surface="interactions".');
        }

        if ($normalizedOption !== null && $normalizedCap !== null && $normalizedOption !== $normalizedCap) {
            throw new InvalidArgumentException('Gemini pinned api_surface option disagrees with capabilities.');
        }

        return $normalizedOption ?? $normalizedCap ?? 'generate_content';
    }
}
