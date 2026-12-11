<?php

declare(strict_types=1);

namespace ControLlm\Infrastructure\AgentHub;

use ControLlm\Contracts\AgentHub\AsyncOperationWake;
use Override;
use Packman\Attributes\Internal;

/**
 * No-op default wake bridge when host does not register a durable workflow wake adapter.
 *
 * @internal
 */
#[Internal]
final readonly class NullAsyncOperationWake implements AsyncOperationWake
{
    #[Override]
    public function wakeForPhysicalCall(string $physicalCallId): bool
    {
        return false;
    }
}
