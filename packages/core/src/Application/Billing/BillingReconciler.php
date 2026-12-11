<?php

declare(strict_types=1);

namespace ControLlm\Application\Billing;

use Carbon\CarbonInterface;
use ControLlm\Contracts\Billing\UsageSource;
use ControLlm\Domain\Dto\Reporting\ReconciliationReport;
use ControLlm\Domain\Dto\Reporting\ReconciliationRow;
use ControLlm\Domain\Dto\Reporting\UsageQuery;
use ControLlm\Errors\BillingExportUnreadable;
use Packman\Attributes\Api;

/**
 * Reconciles tracked ledger usage ({@see UsageSource}) against a normalized billing CSV export.
 */
#[Api(since: '1.0')]
final readonly class BillingReconciler
{
    public function __construct(
        private UsageSource $usageSource,
        private BillingExportCsvReader $csvReader = new BillingExportCsvReader,
        private float $thresholdPercent = 5.0,
        private string $timezone = 'UTC',
    ) {}

    public function reconcile(CarbonInterface $from, CarbonInterface $to, string $exportPath): ReconciliationReport
    {
        $fromDay = BillingExportCsvReader::parseStrictDay($from->format('Y-m-d'), 'period start', $this->timezone);
        $toDay = BillingExportCsvReader::parseStrictDay($to->format('Y-m-d'), 'period end', $this->timezone);
        if ($fromDay->gte($toDay)) {
            throw new BillingExportUnreadable(
                "Invalid reconciliation period: start ({$fromDay->toDateString()}) must be strictly before end ({$toDay->toDateString()}).",
            );
        }

        $exportedByDay = $this->csvReader->readByDay($exportPath, $fromDay, $toDay);

        $usage = $this->usageSource->usage(new UsageQuery(from: $fromDay, to: $toDay, byDay: true));

        $trackedByDay = [];

        foreach ($usage->rows as $row) {
            if ($row->day === null) {
                continue;
            }

            $key = BillingExportCsvReader::parseStrictDay($row->day->format('Y-m-d'), 'usage tracking', $this->timezone)->toDateString();
            if ($row->costMicros < 0) {
                throw new BillingExportUnreadable("Negative tracked spend for {$key}.");
            }
            $trackedByDay[$key] = BillingExportCsvReader::checkedAdd($trackedByDay[$key] ?? 0, $row->costMicros, "daily tracked spend for {$key}");
        }

        $days = array_unique([...array_keys($trackedByDay), ...array_keys($exportedByDay)]);
        sort($days);

        $threshold = $this->thresholdPercent;
        $rows = [];
        $trackedTotal = 0;
        $exportedTotal = 0;
        $sumAbsoluteDeltaMicros = 0;
        $maxDailyDeltaPercent = 0.0;
        $daysExceedingThreshold = 0;

        foreach ($days as $day) {
            $tracked = $trackedByDay[$day] ?? 0;
            $exported = $exportedByDay[$day] ?? 0;
            $delta = $tracked - $exported;
            $absDelta = $delta < 0 ? -$delta : $delta;
            $rowDeltaPercent = $this->percent($delta, $tracked, $exported);

            $date = BillingExportCsvReader::parseStrictDay($day, 'reconciliation report', $this->timezone);

            $rows[] = new ReconciliationRow(
                day: $date,
                trackedMicros: $tracked,
                exportedMicros: $exported,
                deltaMicros: $delta,
                deltaPercent: $rowDeltaPercent,
            );

            $trackedTotal = BillingExportCsvReader::checkedAdd($trackedTotal, $tracked, 'total tracked spend');
            $exportedTotal = BillingExportCsvReader::checkedAdd($exportedTotal, $exported, 'total exported spend');
            $sumAbsoluteDeltaMicros = BillingExportCsvReader::checkedAdd($sumAbsoluteDeltaMicros, $absDelta, 'sum of absolute daily deltas');
            $maxDailyDeltaPercent = max($maxDailyDeltaPercent, $rowDeltaPercent);
            if ($rowDeltaPercent > $threshold) {
                $daysExceedingThreshold++;
            }
        }

        $deltaTotal = $trackedTotal - $exportedTotal;
        $deltaPercent = $this->percent($deltaTotal, $trackedTotal, $exportedTotal);
        $totalExceedsThreshold = $deltaPercent > $threshold;
        $dailyExceedsThreshold = $daysExceedingThreshold > 0;

        return new ReconciliationReport(
            rows: $rows,
            signature: $usage->signature,
            trackedTotalMicros: $trackedTotal,
            exportedTotalMicros: $exportedTotal,
            deltaTotalMicros: $deltaTotal,
            deltaPercent: $deltaPercent,
            thresholdPercent: $threshold,
            exceedsThreshold: $totalExceedsThreshold || $dailyExceedsThreshold,
            exportEmpty: $exportedByDay === [],
            sumAbsoluteDeltaMicros: $sumAbsoluteDeltaMicros,
            maxDailyDeltaPercent: $maxDailyDeltaPercent,
            daysExceedingThreshold: $daysExceedingThreshold,
            totalExceedsThreshold: $totalExceedsThreshold,
            dailyExceedsThreshold: $dailyExceedsThreshold,
        );
    }

    private function percent(int $delta, int $tracked, int $exported): float
    {
        $base = max($tracked, $exported);

        return $base === 0 ? 0.0 : (abs($delta) / $base) * 100;
    }
}
