<?php

declare(strict_types=1);

namespace ControLlm\Domain\Dto\Billing;

use Carbon\CarbonImmutable;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class OpenAiCostBucket
{
    /**
     * @param  list<OpenAiCostLineItem>  $results
     */
    public function __construct(
        public CarbonImmutable $startTime,
        public CarbonImmutable $endTime,
        public string $dayUtc,
        public array $results,
        public int $bucketCostMicros,
    ) {}
}
