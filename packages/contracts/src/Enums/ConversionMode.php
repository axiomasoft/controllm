<?php

declare(strict_types=1);

namespace ControLLM\Contracts\Enums;

enum ConversionMode: string
{
    case FixedCreditsPerUsd = 'fixed_credits_per_usd';
    case ExactMicros = 'exact_micros';
}
