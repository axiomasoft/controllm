<?php

declare(strict_types=1);

namespace ControLlm\Domain\Dto\Billing;

use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class OpenAiCostLineItem
{
    /**
     * @param  numeric-string  $amountUsd
     */
    public function __construct(
        public string $amountUsd,
        public int $amountMicros,
        public string $currency,
        public ?string $projectId,
        public ?string $apiKeyId,
        public ?string $lineItem,
    ) {}
}
