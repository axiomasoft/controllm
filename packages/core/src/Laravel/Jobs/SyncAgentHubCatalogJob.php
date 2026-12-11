<?php

declare(strict_types=1);

namespace ControLlm\Laravel\Jobs;

use ControLlm\Application\AgentHub\AgentHubCatalogSynchronizer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\Attributes\MaxExceptions;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Queue\InteractsWithQueue;
use Packman\Attributes\Api;

/**
 * Queued job synchronizing AgentHub catalog targets and quota snapshots.
 */
#[Api(since: '1.0')]
#[Tries(1)]
#[MaxExceptions(1)]
final class SyncAgentHubCatalogJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $timeout = 180;

    public function __construct(public readonly string $connectionId = 'default') {}

    public function handle(AgentHubCatalogSynchronizer $synchronizer): void
    {
        $synchronizer->sync($this->connectionId);
    }
}
