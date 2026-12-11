<?php

declare(strict_types=1);

namespace ControLlm\Contracts\Execution;

use ControLlm\Domain\Dto\Requests\ReceiptAssessment;
use ControLlm\Domain\Enums\OperationPurpose;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface ReceiptPolicy
{
    public function assess(OperationPurpose $purpose, int $status, string $body): ReceiptAssessment;
}
