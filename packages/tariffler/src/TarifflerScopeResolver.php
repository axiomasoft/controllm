<?php

declare(strict_types=1);

namespace ControLLM\Tariffler;

use Tariffler\Core\Data\Ref;

final readonly class TarifflerScopeResolver
{
    public function accountRef(string $namespace, string $accountId): Ref
    {
        return new Ref($namespace, 'account', $accountId);
    }

    public function sourceRef(string $namespace, string $channel, string $scopeKey): Ref
    {
        return new Ref($namespace, $channel, $scopeKey);
    }
}
