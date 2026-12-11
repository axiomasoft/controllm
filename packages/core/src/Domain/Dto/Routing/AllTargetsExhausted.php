<?php

declare(strict_types=1);

namespace ControLlm\Domain\Dto\Routing;

use Carbon\CarbonImmutable;
use Packman\Attributes\Api;

/**
 * Returned when zero eligible LLM execution targets remain for a request.
 */
#[Api(since: '1.0')]
final readonly class AllTargetsExhausted
{
    /**
     * @param  array<string, mixed>  $diagnostics
     */
    public function __construct(
        public CarbonImmutable $nextRetryAt,
        public array $diagnostics = [],
    ) {}
}
