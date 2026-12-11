<?php

declare(strict_types=1);

namespace ControLlm\Filament\Contracts;

use Filament\Actions\Action;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Allows host applications to contribute extra Filament actions to ControLlm resources.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface ResourceActionExtension
{
    /** @return list<Action> */
    public function headerActionsFor(string $resourceClass): array;

    /** @return list<Action> */
    public function recordActionsFor(string $resourceClass): array;

    /** @return list<Action> */
    public function tableActionsFor(string $resourceClass): array;
}
