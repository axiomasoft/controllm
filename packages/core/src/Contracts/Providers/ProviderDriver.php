<?php

declare(strict_types=1);

namespace ControLlm\Contracts\Providers;

use ControLlm\Contracts\Execution\ReceiptPolicy;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface ProviderDriver
{
    public function key(): string;

    public function wireCodec(): ProviderWireCodec;

    public function receiptPolicy(): ReceiptPolicy;
}
