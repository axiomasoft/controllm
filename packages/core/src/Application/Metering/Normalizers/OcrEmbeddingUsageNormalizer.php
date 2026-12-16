<?php

declare(strict_types=1);

namespace ControLlm\Application\Metering\Normalizers;

use ControLlm\Contracts\Metering\UsageNormalizer;
use ControLlm\Domain\Dto\Metering\AttemptBinding;
use ControLlm\Domain\Dto\Metering\ModelSpec;
use ControLlm\Domain\Dto\Metering\NormalizedUsage;
use ControLlm\Domain\Dto\Metering\UsageReceipt;
use Override;
use Packman\Attributes\Api;

/**
 * Normalizes OCR, document-page, image, and embedding usage payloads.
 */
#[Api(since: '1.3')]
final readonly class OcrEmbeddingUsageNormalizer implements UsageNormalizer
{
    #[Override]
    public function supports(string $provider): bool
    {
        return in_array($provider, ['ocr', 'embeddings', 'ocr_embedding'], true);
    }

    #[Override]
    public function normalizeReceipt(array|string $rawPayload, ModelSpec $spec, AttemptBinding $binding): UsageReceipt
    {
        return UsageNormalizerRegistry::fromCounters($this, $rawPayload, $spec, $binding);
    }

    #[Override]
    public function normalize(string $model, array $rawPayload, bool $confirmed = true): NormalizedUsage
    {
        PayloadCounterReader::requireAny($rawPayload, 'ocr_pages', 'embedding_tokens', 'image_units', 'document_pages', 'total_tokens', 'image_input_count');

        return new NormalizedUsage(
            provider: 'ocr_embedding',
            model: $model,
            imageUnits: PayloadCounterReader::counter($rawPayload, array_key_exists('image_units', $rawPayload) ? 'image_units' : 'image_input_count'),
            embeddingTokens: PayloadCounterReader::counter($rawPayload, array_key_exists('embedding_tokens', $rawPayload) ? 'embedding_tokens' : 'total_tokens'),
            ocrPages: PayloadCounterReader::counter($rawPayload, array_key_exists('ocr_pages', $rawPayload) ? 'ocr_pages' : 'document_pages'),
            usageConfirmed: $confirmed,
        );
    }
}
