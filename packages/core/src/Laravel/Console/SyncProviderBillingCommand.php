<?php

declare(strict_types=1);

namespace ControLlm\Laravel\Console;

use ControLlm\Application\Billing\ProviderBillingSyncService;
use ControLlm\Contracts\Security\CredentialResolver;
use Illuminate\Console\Command;
use Override;
use Packman\Attributes\Api;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Reconciles provider billing spend against the local financial ledger and evaluates spend guards.
 */
#[Api(since: '1.0')]
#[AsCommand(name: 'llm:billing:sync')]
final class SyncProviderBillingCommand extends Command
{
    #[Override]
    protected $signature = 'llm:billing:sync {--days=7 : Reconciliation window in days (1..180)}';

    #[Override]
    protected $description = 'Synchronize LLM account spend from provider billing APIs and evaluate spend guards';

    public function handle(ProviderBillingSyncService $billingSync, CredentialResolver $credentials): int
    {
        $days = filter_var(
            $this->option('days'),
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1, 'max_range' => 180]],
        );

        if ($days === false) {
            $this->error('Invalid --days option: expected integer between 1 and 180.');

            return self::INVALID;
        }

        $adminKey = $credentials->resolve('openai_admin');
        if (! is_string($adminKey) || trim($adminKey) === '') {
            $this->info('OpenAI Admin credential is not configured; executing local spend-guard evaluation only.');
        }

        $result = $billingSync->sync(windowDays: $days, openAiAdminKey: $adminKey);

        if ($result->openAiSynced) {
            $this->info(sprintf(
                'OpenAI Costs API (%d d): $%s, reconciled=%d, drift=%d.',
                $result->windowDays,
                bcdiv((string) $result->openAiReportedTotalMicros, '1000000', 4),
                count($result->reconciledAccountIds),
                count($result->driftAccountIds),
            ));
        }

        if ($result->openAiSyncError !== null) {
            $this->warn('OpenAI Costs API sync failed (local spend guard completed): '.$result->openAiSyncError);
        }

        if ($result->pausedAccountIds !== []) {
            $this->warn(sprintf('Spend guard paused accounts: %d.', count($result->pausedAccountIds)));
        }

        if ($result->lowBalanceAccountIds !== []) {
            $this->warn(sprintf('Low-balance accounts detected: %d.', count($result->lowBalanceAccountIds)));
        }

        return self::SUCCESS;
    }
}
