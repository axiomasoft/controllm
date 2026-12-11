<?php

declare(strict_types=1);

namespace ControLlm\Domain\Dto\Routing;

use Packman\Attributes\Api;

/**
 * Pure immutable snapshot of a routing candidate passed to Static eligibility and scoring rules.
 */
#[Api(since: '1.0')]
final readonly class TargetCandidate
{
    /**
     * @param  list<string>  $capabilities
     */
    public function __construct(
        public string $targetId,
        public string $accountId,
        public string $providerKey,
        public string $modelKey,
        public string $billingTier,
        public string $billingMode,
        public int $effectiveContextTokens,
        public array $capabilities,
        public int $priority,
        public bool $isActive = true,
        public bool $locallyEnabled = true,
        public bool $isAvailableRemote = true,
        public ?string $availability = 'ready',
    ) {}
}
