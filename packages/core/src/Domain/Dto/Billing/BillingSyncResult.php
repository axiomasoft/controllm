<?php

declare(strict_types=1);

namespace ControLlm\Domain\Dto\Billing;

use Packman\Attributes\Api;

/**
 * Summary of a billing sync and 10-minute spend guard pass.
 */
#[Api(since: '1.0')]
final readonly class BillingSyncResult
{
    /**
     * @param  list<string>  $reconciledAccountIds
     * @param  list<string>  $driftAccountIds
     * @param  list<string>  $pausedAccountIds
     * @param  list<string>  $lowBalanceAccountIds
     */
    public function __construct(
        public int $windowDays,
        public bool $openAiSynced,
        public int $openAiReportedTotalMicros,
        public array $reconciledAccountIds = [],
        public array $driftAccountIds = [],
        public array $pausedAccountIds = [],
        public array $lowBalanceAccountIds = [],
        public ?string $openAiSyncError = null,
    ) {}
}
