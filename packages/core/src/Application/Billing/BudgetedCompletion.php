<?php

declare(strict_types=1);

namespace ControLlm\Application\Billing;

use ControLlm\Application\Providers\YandexAiStudioClient;
use ControLlm\Domain\Enums\PrivacyTier;
use ControLlm\Errors\BudgetProblemException;
use Packman\Attributes\Api;

/**
 * Atomic localized inference coordinator pairing DPA admission, budget reservation, dispatch fence, and settlement.
 */
#[Api(since: '1.3')]
final readonly class BudgetedCompletion
{
    public function __construct(
        private ScopedBudgetLedger $ledger,
        private YandexAiStudioClient $provider,
    ) {}

    /** @return array{text: string, receipt: array{idempotency_key: string, state: string, debit_minor: string, debt_minor: string, currency: string, billing_period: string}} */
    public function complete(
        string $reservationId,
        string $walletId,
        string $upperBoundMinor,
        string $prompt,
        int $maxTokens,
        PrivacyTier $tier = PrivacyTier::TIER_B_RF_LOCALIZED,
    ): array {
        $this->provider->requireAvailable($tier);
        $this->ledger->reserve($reservationId, $walletId, $upperBoundMinor);
        $this->ledger->dispatch($reservationId);

        try {
            $result = $this->provider->complete($prompt, $maxTokens, $tier);
        } catch (BudgetProblemException $failure) {
            $this->ledger->cancel($reservationId);
            throw $failure;
        }

        return [
            'text' => $result['text'],
            'receipt' => $this->ledger->settle($reservationId, $result['usage'], $result['partial']),
        ];
    }
}
