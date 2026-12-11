<?php

declare(strict_types=1);

namespace ControLlm\Infrastructure\Events;

use Carbon\CarbonImmutable;
use ControLlm\Contracts\Events\LlmAlertNotifier;
use Override;
use Packman\Attributes\Internal;
use Psr\Log\LoggerInterface;

/**
 * Default PSR-3 logging alert notifier when the host does not bind a chat/email alert gateway.
 *
 * @internal
 */
#[Internal]
final readonly class PsrLogLlmAlertNotifier implements LlmAlertNotifier
{
    public function __construct(
        private ?LoggerInterface $logger = null,
    ) {}

    #[Override]
    public function notifyAllRoutesExhausted(
        array $accountSummaries,
        int $pendingDocuments,
        ?CarbonImmutable $nextRetryAt,
    ): void {
        $this->logger?->warning('controllm.alerts.all_routes_exhausted', [
            'accounts' => $accountSummaries,
            'pending_documents' => $pendingDocuments,
            'next_retry_at' => $nextRetryAt?->toIso8601String(),
        ]);
    }

    #[Override]
    public function notifyAllRoutesRecovered(string $resolvedLabel, string $modelKey, bool $force = false): void
    {
        $this->logger?->info('controllm.alerts.all_routes_recovered', [
            'account' => $resolvedLabel,
            'model' => $modelKey,
            'forced' => $force,
        ]);
    }

    #[Override]
    public function notifyBillingGroupPaused(
        string $billingGroupId,
        array $affectedLabels,
        string $reason,
    ): void {
        $this->logger?->warning('controllm.alerts.billing_group_paused', [
            'billing_group_id' => $billingGroupId,
            'affected_labels' => $affectedLabels,
            'reason' => $reason,
        ]);
    }

    #[Override]
    public function notifyBillingGroupRecovered(
        string $billingGroupId,
        array $recoveredLabels,
        string $topUpUsd,
        string $actor,
    ): void {
        $this->logger?->info('controllm.alerts.billing_group_recovered', [
            'billing_group_id' => $billingGroupId,
            'recovered_labels' => $recoveredLabels,
            'top_up_usd' => $topUpUsd,
            'actor' => $actor,
        ]);
    }

    #[Override]
    public function notifySpendGuardPaused(
        string $dedupKey,
        string $title,
        string $details,
    ): void {
        $this->logger?->warning('controllm.alerts.spend_guard_paused', [
            'dedup_key' => $dedupKey,
            'title' => $title,
            'details' => $details,
        ]);
    }

    #[Override]
    public function notifyBillingDriftWarning(
        string $accountId,
        string $accountLabel,
        string $driftPct,
        string $ledgerUsd,
        string $providerUsd,
    ): void {
        $this->logger?->warning('controllm.alerts.billing_drift_warning', [
            'account_id' => $accountId,
            'account_label' => $accountLabel,
            'drift_pct' => $driftPct,
            'ledger_usd' => $ledgerUsd,
            'provider_usd' => $providerUsd,
        ]);
    }

    #[Override]
    public function notifyLowBalance(
        string $accountId,
        string $accountLabel,
        string $remainingUsd,
        bool $critical,
    ): void {
        $this->logger?->warning('controllm.alerts.low_balance', [
            'account_id' => $accountId,
            'account_label' => $accountLabel,
            'remaining_usd' => $remainingUsd,
            'critical' => $critical,
        ]);
    }

    #[Override]
    public function notifyTopUpRecorded(
        string $accountLabel,
        string $topUpUsd,
        string $actor,
        string $currentStatus,
    ): void {
        $this->logger?->info('controllm.alerts.top_up_recorded', [
            'account_label' => $accountLabel,
            'top_up_usd' => $topUpUsd,
            'actor' => $actor,
            'current_status' => $currentStatus,
        ]);
    }
}
