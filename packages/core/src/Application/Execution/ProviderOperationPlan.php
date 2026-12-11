<?php

declare(strict_types=1);

namespace ControLlm\Application\Execution;

use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\PricingSnapshot;
use ControLlm\Domain\Dto\Requests\RequestIdentity;
use InvalidArgumentException;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class ProviderOperationPlan
{
    public function __construct(
        public RequestIdentity $identity,
        public PinnedLlmContext $context,
        public PricingSnapshot $pricing,
        public string $consumerCorrelationId,
        public int $maxPhysicalAttempts = 3,
        public ?ProviderGenerationInput $generation = null,
        public ?string $spendScopeKey = null,
    ) {
        if ($identity->purpose !== $pricing->purpose || $consumerCorrelationId === '' || $maxPhysicalAttempts < 1 || $maxPhysicalAttempts > 10
            || ($spendScopeKey !== null && $spendScopeKey === '')) {
            throw new InvalidArgumentException('Invalid operation plan.');
        }
        $maxOutput = $context->options['max_output_tokens'] ?? null;
        if (is_int($maxOutput) && $pricing->outputMaxTokens < $maxOutput) {
            throw new InvalidArgumentException('Output bound is below the pinned model option.');
        }
    }
}
