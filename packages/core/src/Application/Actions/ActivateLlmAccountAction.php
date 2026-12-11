<?php

declare(strict_types=1);

namespace ControLlm\Application\Actions;

use ControLlm\Contracts\Events\LlmIncidentGateway;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use ControLlm\Infrastructure\Repositories\Catalog\LlmAccountRepository;
use Packman\Attributes\Api;
use Throwable;

/**
 * Reactivates a suspended LLM account and optionally resumes paused host scopes.
 */
#[Api(since: '1.0')]
final readonly class ActivateLlmAccountAction
{
    public function __construct(
        private LlmAccountRepository $accounts,
        private ?LlmIncidentGateway $incidents = null,
    ) {}

    public function execute(
        string $accountId,
        string $actor,
        string $reason = 'Balance topped up',
        bool $resumePausedAnalysis = false,
        ?int $actorId = null,
    ): LlmAccount {
        $account = $this->accounts->reactivateAccount(
            accountId: $accountId,
            actor: $actor,
            reason: $reason,
        );

        try {
            $this->incidents?->resolveAllRoutesExhausted();
            if ($resumePausedAnalysis) {
                $this->incidents?->resumeAnalysisScopes(
                    reason: sprintf('Activated LLM account %s (%s): %s', $account->label, $actor, $reason),
                    changedBy: $actorId,
                );
            }
        } catch (Throwable) {
            // Incident/scope resolution must not block account reactivation.
        }

        return $account;
    }
}
