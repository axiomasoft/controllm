<?php

declare(strict_types=1);

namespace ControLlm\Laravel\Console;

use ControLlm\Infrastructure\Repositories\Request\RequestRepository;
use Illuminate\Console\Command;
use Override;
use Packman\Attributes\Api;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Inspects or releases stale unknown LLM budget reservations with an audited trail.
 */
#[Api(since: '1.0')]
#[AsCommand(name: 'llm:reservations:reconcile')]
final class ReconcileUnknownReservationsCommand extends Command
{
    #[Override]
    protected $signature = 'llm:reservations:reconcile
        {--account= : Budget account ID to filter}
        {--older-than-hours=24 : Release unknown reservations older than N hours}
        {--reason=Stale unknown reservation reconciled against provider billing : Audit reason}
        {--dry-run : Show matching reservations without modifying ledger}';

    #[Override]
    protected $description = 'Inspect or release stale unknown LLM budget reservations with audit trail';

    public function handle(RequestRepository $requests): int
    {
        $rawHours = $this->option('older-than-hours');
        $hours = is_numeric($rawHours) ? max(1, (int) $rawHours) : 24;
        $account = $this->option('account');
        $accountId = is_string($account) && trim($account) !== '' ? trim($account) : null;
        $rawReason = $this->option('reason');
        $reason = is_string($rawReason) && trim($rawReason) !== ''
            ? trim($rawReason)
            : 'Stale unknown reservation reconciled';
        $dryRun = $this->option('dry-run') === true;

        $result = $requests->releaseStaleUnknownReservations(
            olderThanHours: $hours,
            actor: 'cli:llm:reservations:reconcile',
            reason: $reason,
            accountId: $accountId,
            dryRun: $dryRun,
        );

        $this->info(sprintf(
            '%s: matched=%d, released=%d, amount=%s',
            $dryRun ? 'DRY-RUN' : 'RECONCILED',
            $result['matched'],
            $result['released'],
            $result['released_amount'],
        ));

        return self::SUCCESS;
    }
}
