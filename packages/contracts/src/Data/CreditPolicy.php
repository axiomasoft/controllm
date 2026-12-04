<?php

declare(strict_types=1);

namespace ControLLM\Contracts\Data;

use ControLLM\Contracts\Enums\ConversionMode;

final readonly class CreditPolicy
{
    public function __construct(
        public string $policyId,
        public int $version = 1,
        public ConversionMode $conversionMode = ConversionMode::FixedCreditsPerUsd,
        public int $creditScale = 0,
        public string $creditsPerUsdNumerator = '1',
        public string $creditsPerUsdDenominator = '1',
    ) {}
}
