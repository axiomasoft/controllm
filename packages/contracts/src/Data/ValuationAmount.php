<?php

declare(strict_types=1);

namespace ControLLM\Contracts\Data;

final readonly class ValuationAmount
{
    public function __construct(
        public string $creditsMinor,
        public int $creditScale = 0,
    ) {}
}
