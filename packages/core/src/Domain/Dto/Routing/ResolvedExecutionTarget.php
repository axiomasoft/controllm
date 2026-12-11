<?php

declare(strict_types=1);

namespace ControLlm\Domain\Dto\Routing;

use Packman\Attributes\Api;
use ControLlm\Domain\Dto\Requests\PricingSnapshot;
use ControLlm\Infrastructure\Eloquent\ExecutionTarget;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use ControLlm\Infrastructure\Eloquent\LlmModel;
use ControLlm\Infrastructure\Eloquent\LlmRoutingPolicy;

/**
 * Resolved execution target, policy, pricing snapshot, and call configuration.
 */
#[Api(since: '1.0')]
final readonly class ResolvedExecutionTarget
{
    public function __construct(
        public LlmAccount $account,
        public LlmModel $model,
        public ExecutionTarget $target,
        public LlmRoutingPolicy $policy,
        public PricingSnapshot $pricing,
        public string $inputMode,
        public string $plannedCacheTtl,
        public ?string $resolvedEffort,
        public float $score,
        public string $serviceTier = 'standard',
        public int $expectedPrefixReuses = 1,
        public ?string $apiSurface = null,
    ) {}
}
