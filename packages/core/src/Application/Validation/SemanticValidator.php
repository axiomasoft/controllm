<?php

declare(strict_types=1);

namespace ControLlm\Application\Validation;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** @template-contravariant T of object */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface SemanticValidator
{
    /**
     * @param  T  $data
     * @return list<string>
     */
    public function errors(object $data): array;
}
