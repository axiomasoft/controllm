<?php

declare(strict_types=1);

namespace ControLlm\Contracts\Routing;

use ControLlm\Domain\Dto\Routing\RoutingContext;
use ControLlm\Domain\Dto\Routing\TargetCandidate;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface TargetScoringRule
{
    public function key(): string;

    /** Integer score contribution (no floats so summation is associative and deterministic). */
    public function score(TargetCandidate $candidate, RoutingContext $context): int;
}
