<?php

declare(strict_types=1);

namespace ControLlm\Contracts\Execution;

use ControLlm\Domain\Dto\Requests\ReceiptAssessment;
use ControLlm\Domain\Enums\OperationPurpose;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface HeaderAwareReceiptPolicy extends ReceiptPolicy
{
    /**
     * @param  array<string, string|list<string>>  $headers
     */
    public function assessWithHeaders(OperationPurpose $purpose, int $status, string $body, array $headers): ReceiptAssessment;
}
