<?php

declare(strict_types=1);

namespace ControLlm\Domain\Enums;

use Packman\Attributes\Api;

/**
 * Credit conversion strategies for zero-float dual valuation (provider COGS <-> AI credits).
 */
#[Api(since: '1.3')]
enum ConversionMode: string
{
    case ReferenceModelAnchor = 'reference_model_anchor';
    case CostMultiplier = 'cost_multiplier';
    case ExplicitPerModelWeights = 'explicit_per_model_weights';
}
