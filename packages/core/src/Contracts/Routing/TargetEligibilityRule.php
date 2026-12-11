<?php

declare(strict_types=1);

namespace ControLlm\Contracts\Routing;

use ControLlm\Domain\Dto\Routing\RoutingContext;
use ControLlm\Domain\Dto\Routing\RuleVerdict;
use ControLlm\Domain\Dto\Routing\TargetCandidate;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface TargetEligibilityRule
{
    /** Stable snake_case key, unique within the slot; appears in reason codes and alerts. */
    public function key(): string;

    /** Pure function: 0 I/O, 0 DB, 0 config(), 0 Eloquent. Can only deny. */
    public function evaluate(TargetCandidate $candidate, RoutingContext $context): RuleVerdict;
}
