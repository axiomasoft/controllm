<?php

declare(strict_types=1);

namespace ControLlm\Infrastructure\Security;

use ControLlm\Contracts\Authorization\TenantContextResolver;
use Override;
use Packman\Attributes\Internal;

/**
 * Single-tenant default resolver returning a fixed tenant key.
 *
 * @internal
 */
#[Internal]
final readonly class SingleTenantContextResolver implements TenantContextResolver
{
    public function __construct(
        private string $tenantKey = 'default',
    ) {}

    #[Override]
    public function currentTenantKey(): string
    {
        return $this->tenantKey;
    }
}
