<?php

declare(strict_types=1);

namespace ControLlm\TarifflerBridge\Coordination;

use Illuminate\Database\PostgresConnection;
use InvalidArgumentException;
use Packman\Attributes\Api;
use Packman\Plugins\Contracts\Contributions\Extensions;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\CommandIdentity;
use Tariffler\Core\Data\Ref;
use Tariffler\Quotas\Contracts\MeterDefinition;
use Tariffler\Quotas\Data\AllocationResult;
use Tariffler\Quotas\Data\PreapprovedBasis;
use Tariffler\Quotas\Data\PreparedCorrectionCommand;
use Tariffler\Quotas\Data\PreparedRecordCommand;
use Tariffler\Quotas\Data\PreparedReserveCommand;
use Tariffler\Quotas\Data\PreparedSettleCommand;
use Tariffler\Quotas\Data\ReservationReceipt;
use Tariffler\Quotas\Data\UsageFact;
use Tariffler\Quotas\Usage\CorrectUsage;
use Tariffler\Quotas\Usage\ReserveUsage;
use Tariffler\Quotas\Usage\SettleUsage;

/**
 * Coordinates AI credit quota reservation, settlement, recording, and correction via Tariffler Quotas.
 */
#[Api(since: '1.3')]
final readonly class MeteredUsageCoordinator
{
    public function __construct(
        private Extensions $extensions,
        private ReserveUsage $reserves,
        private SettleUsage $settlements,
        private CorrectUsage $corrections,
    ) {}

    /**
     * @param  array<string, mixed>  $upperBounds
     * @param  array<string, mixed>  $params
     */
    public function estimate(array $upperBounds, array $params): string
    {
        return $this->meter()->estimate($upperBounds, $params);
    }

    /** @param array<string, mixed> $params */
    public function measureFact(UsageFact $fact, array $params): UsageFact
    {
        $meter = $this->meter();
        if ($fact->unit !== $meter->describe()['unit']) {
            throw new InvalidArgumentException('Usage fact unit does not match the AI credit meter.');
        }

        return new UsageFact(
            source: $fact->source,
            factId: $fact->factId,
            attempt: $fact->attempt,
            meter: $fact->meter,
            unit: $fact->unit,
            quantity: $meter->measure($fact->breakdown, $params),
            from: $fact->from,
            until: $fact->until,
            evidence: $fact->evidence,
            breakdown: $fact->breakdown,
            workRef: $fact->workRef,
            revision: $fact->revision,
            predecessorDigest: $fact->predecessorDigest,
            snapshotId: $fact->snapshotId,
            final: $fact->final,
            positions: $fact->positions,
        );
    }

    /**
     * @param  array<string, mixed>  $upperBounds
     * @param  array<string, mixed>  $params
     */
    public function reserve(CommandIdentity $identity, AccessQuery $query, string $meter, array $upperBounds, array $params): ReservationReceipt
    {
        return $this->reserves->reserve($identity, $query, $meter, $this->estimate($upperBounds, $params));
    }

    /**
     * @param  array<string, mixed>  $upperBounds
     * @param  array<string, mixed>  $params
     */
    public function prepareReserve(CommandIdentity $identity, AccessQuery $query, string $meter, array $upperBounds, array $params): PreparedReserveCommand
    {
        return $this->reserves->prepareReserve($identity, $query, $meter, $this->estimate($upperBounds, $params));
    }

    public function executePreparedReserve(PostgresConnection $db, PreparedReserveCommand $prepared): ReservationReceipt
    {
        return $this->reserves->executePreparedReserve($db, $prepared);
    }

    /** @param array<string, mixed> $params */
    public function settle(CommandIdentity $identity, AccessQuery $query, string $reservation, UsageFact $fact, array $params): AllocationResult
    {
        return $this->settlements->settle($identity, $query, $reservation, $this->measureFact($fact, $params));
    }

    /** @param array<string, mixed> $params */
    public function prepareSettle(CommandIdentity $identity, AccessQuery $query, string $reservation, UsageFact $fact, array $params): PreparedSettleCommand
    {
        return $this->settlements->prepareSettle($identity, $query, $reservation, $this->measureFact($fact, $params));
    }

    public function executePreparedSettle(PostgresConnection $db, PreparedSettleCommand $prepared): AllocationResult
    {
        return $this->settlements->executePreparedSettle($db, $prepared);
    }

    /** @param array<string, mixed> $params */
    public function record(CommandIdentity $identity, AccessQuery $query, PreapprovedBasis $basis, UsageFact $fact, array $params): AllocationResult
    {
        return $this->settlements->record($identity, $query, $basis, $this->measureFact($fact, $params));
    }

    /** @param array<string, mixed> $params */
    public function prepareRecord(CommandIdentity $identity, AccessQuery $query, PreapprovedBasis $basis, UsageFact $fact, array $params): PreparedRecordCommand
    {
        return $this->settlements->prepareRecord($identity, $query, $basis, $this->measureFact($fact, $params));
    }

    public function executePreparedRecord(PostgresConnection $db, PreparedRecordCommand $prepared): AllocationResult
    {
        return $this->settlements->executePreparedRecord($db, $prepared);
    }

    /** @param array<string, mixed> $params */
    public function correct(CommandIdentity $identity, AccessQuery $query, UsageFact $replacement, Ref $reason, array $params): AllocationResult
    {
        return $this->corrections->correct($identity, $query, $this->measureFact($replacement, $params), $reason);
    }

    /** @param array<string, mixed> $params */
    public function prepareCorrection(CommandIdentity $identity, AccessQuery $query, UsageFact $replacement, Ref $reason, array $params): PreparedCorrectionCommand
    {
        return $this->corrections->prepareCorrection($identity, $query, $this->measureFact($replacement, $params), $reason);
    }

    public function executePreparedCorrection(PostgresConnection $db, PreparedCorrectionCommand $prepared): AllocationResult
    {
        return $this->corrections->executePreparedCorrection($db, $prepared);
    }

    private function meter(): MeterDefinition
    {
        return $this->extensions->handler(MeterDefinition::class, 'ai.credits');
    }
}
