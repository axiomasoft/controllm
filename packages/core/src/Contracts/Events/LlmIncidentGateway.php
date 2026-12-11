<?php

declare(strict_types=1);

namespace ControLlm\Contracts\Events;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Incident & pipeline backlog bridge implemented outside the ControLlm domain.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface LlmIncidentGateway
{
    /**
     * @param  array<string, int|string>  $evidence
     */
    public function openAllRoutesExhausted(array $evidence): void;

    public function resolveAllRoutesExhausted(): bool;

    public function countPendingDocuments(): int;

    /**
     * @return list<string>
     */
    public function pauseAnalysisScopes(string $reason): array;

    /**
     * @return list<string>
     */
    public function resumeAnalysisScopes(string $reason, ?int $changedBy = null): array;
}
