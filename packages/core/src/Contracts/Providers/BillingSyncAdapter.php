<?php

declare(strict_types=1);

namespace ControLlm\Contracts\Providers;

use ControLlm\Domain\Dto\Billing\BillingSyncResult;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use DateTimeImmutable;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface BillingSyncAdapter
{
    public function supports(LlmAccount $account): bool;

    public function sync(LlmAccount $account, DateTimeImmutable $from, DateTimeImmutable $to): BillingSyncResult;
}
