<?php

declare(strict_types=1);

namespace ControLLM\Contracts\Data;

final readonly class DualValuation
{
    public function __construct(
        public ValuationAmount $amount,
        public string $providerCostMicros = '0',
        public string $usdCostMicros = '0',
        public bool $estimated = false,
    ) {}
}
