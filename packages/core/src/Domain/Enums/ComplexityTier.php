<?php

declare(strict_types=1);

namespace ControLlm\Domain\Enums;

use Packman\Attributes\Api;

/**
 * Complexity tier for model routing policies (`routing_policies.complexity_tier`).
 */
#[Api(since: '1.0')]
enum ComplexityTier: string
{
    case Triage = 'triage';
    case Low = 'low';
    case Medium = 'medium';
    case High = 'high';
    case Any = 'any';

    public function label(): string
    {
        return match ($this) {
            self::Triage => 'Triage',
            self::Low => 'Low',
            self::Medium => 'Medium',
            self::High => 'High',
            self::Any => 'Any',
        };
    }
}
