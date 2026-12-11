<?php

declare(strict_types=1);

namespace ControLlm\Contracts\Validation;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Optional structural validation contract declared by a structured-output response DTO.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface StructurallyValidatable
{
    public function structuralError(): ?string;
}
