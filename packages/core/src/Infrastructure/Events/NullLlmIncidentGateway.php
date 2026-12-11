<?php

declare(strict_types=1);

namespace ControLlm\Infrastructure\Events;

use ControLlm\Contracts\Events\LlmIncidentGateway;
use Override;
use Packman\Attributes\Internal;

/**
 * No-op incident gateway when the host does not manage external pause/incident scopes.
 *
 * @internal
 */
#[Internal]
final readonly class NullLlmIncidentGateway implements LlmIncidentGateway
{
    #[Override]
    public function openAllRoutesExhausted(array $evidence): void {}

    #[Override]
    public function resolveAllRoutesExhausted(): bool
    {
        return false;
    }

    #[Override]
    public function countPendingDocuments(): int
    {
        return 0;
    }

    #[Override]
    public function pauseAnalysisScopes(string $reason): array
    {
        return [];
    }

    #[Override]
    public function resumeAnalysisScopes(string $reason, ?int $changedBy = null): array
    {
        return [];
    }
}
