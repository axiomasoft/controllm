<?php

declare(strict_types=1);

namespace ControLlm\Domain\Dto\Routing;

use Packman\Attributes\Api;

/**
 * Pure immutable routing context passed to Static eligibility and scoring rules.
 */
#[Api(since: '1.0')]
final readonly class RoutingContext
{
    /**
     * @param  list<string>  $excludedTargetIds
     * @param  array<string, scalar>  $attributes
     */
    public function __construct(
        public string $canonicalPurpose,
        public string $complexityTier,
        public string $scopeKey,
        public ?string $spendScopeKey = null,
        public ?int $pageCount = null,
        public bool $scannedPdf = false,
        public int $expectedPrefixReuses = 0,
        public int $promptTokens = 0,
        public bool $requiresRawPdfVision = false,
        public bool $allowPaidApiFallback = false,
        public array $excludedTargetIds = [],
        public array $attributes = [],
    ) {}
}
