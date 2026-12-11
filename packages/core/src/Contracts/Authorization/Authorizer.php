<?php

declare(strict_types=1);

namespace ControLlm\Contracts\Authorization;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface Authorizer
{
    public function allows(?Authenticatable $user, string $ability, ?Model $record = null): bool;
}
