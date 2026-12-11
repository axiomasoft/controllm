<?php

declare(strict_types=1);

namespace ControLlm\Infrastructure\Security;

use ControLlm\Contracts\Authorization\Authorizer;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Override;
use Packman\Attributes\Internal;

/**
 * Fail-closed default authorizer denying all abilities unless overridden by the host.
 *
 * @internal
 */
#[Internal]
final readonly class DenyAuthorizer implements Authorizer
{
    #[Override]
    public function allows(?Authenticatable $user, string $ability, ?Model $record = null): bool
    {
        return false;
    }
}
