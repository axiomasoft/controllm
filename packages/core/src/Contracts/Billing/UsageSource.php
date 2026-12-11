<?php

declare(strict_types=1);

namespace ControLlm\Contracts\Billing;

use ControLlm\Domain\Dto\Reporting\UsageQuery;
use ControLlm\Domain\Dto\Reporting\UsageReport;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Provider-agnostic LLM spend source.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface UsageSource
{
    public function usage(UsageQuery $query): UsageReport;
}
