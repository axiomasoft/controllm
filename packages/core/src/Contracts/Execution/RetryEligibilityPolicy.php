<?php

declare(strict_types=1);

namespace ControLlm\Contracts\Execution;

use ControLlm\Domain\Dto\Routing\RetryCandidate;
use ControLlm\Domain\Dto\Routing\RetryDecision;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface RetryEligibilityPolicy
{
    public function decide(RetryCandidate $candidate): RetryDecision;
}
