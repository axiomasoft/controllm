<?php

declare(strict_types=1);

namespace ControLlm\Laravel\Console;

use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use ControLlm\Application\Billing\BillingReconciler;
use ControLlm\Domain\Dto\Reporting\ReconciliationReport;
use ControLlm\Domain\Dto\Reporting\ReconciliationRow;
use ControLlm\Errors\BillingExportUnreadable;
use Illuminate\Console\Command;
use Override;
use Packman\Attributes\Api;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Reconciles tracked LLM ledger spend against a normalized provider billing CSV export.
 */
#[Api(since: '1.0')]
#[AsCommand(name: 'llm:cost-reconcile')]
final class CostReconcileCommand extends Command
{
    #[Override]
    protected $signature = 'llm:cost-reconcile
        {--from= : Start of period YYYY-MM-DD (inclusive)}
        {--to= : End of period YYYY-MM-DD (exclusive)}
        {--file= : Path to normalized billing CSV export (date,cost[,currency,service,sku])}
        {--fail-on-breach : Return non-zero exit code if delta exceeds threshold}';

    #[Override]
    protected $description = 'Reconcile tracked LLM spend against a normalized provider billing CSV export';

    public function handle(BillingReconciler $reconciler): int
    {
        $from = $this->parseDateOption('from');
        $to = $this->parseDateOption('to');
        $rawFile = $this->option('file');
        $file = is_string($rawFile) ? $rawFile : '';

        if ($from === null || $to === null || $file === '') {
            $this->error('Required options: --from=YYYY-MM-DD --to=YYYY-MM-DD --file=<csv_path>.');

            return self::FAILURE;
        }

        if ($from->gte($to)) {
            $this->error("Invalid reconciliation window: --from ({$from->toDateString()}) must be before --to ({$to->toDateString()}).");

            return self::FAILURE;
        }

        try {
            $report = $reconciler->reconcile($from, $to, $file);
        } catch (BillingExportUnreadable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if ($report->exportEmpty) {
            $this->warn('Export contains no rows for the specified window.');
            $this->line($report->signature->toLine());

            return self::SUCCESS;
        }

        $this->renderTable($report);
        $this->renderTotals($report);
        $this->line($report->signature->toLine());

        if (! $report->exceedsThreshold) {
            $this->info(sprintf('Delta %.2f%% is within threshold %.2f%%.', $report->deltaPercent, $report->thresholdPercent));

            return self::SUCCESS;
        }

        if (! $report->totalExceedsThreshold && $report->dailyExceedsThreshold) {
            $this->warn(sprintf(
                'Daily delta up to %.2f%% (%d days, sum |delta| %s, total delta %.2f%%) exceeds threshold %.2f%%.',
                $report->maxDailyDeltaPercent,
                $report->daysExceedingThreshold,
                $this->formatUsd($report->sumAbsoluteDeltaMicros),
                $report->deltaPercent,
                $report->thresholdPercent,
            ));
        } else {
            $this->warn(sprintf(
                'Delta %.2f%% exceeds threshold %.2f%%.',
                $report->deltaPercent,
                $report->thresholdPercent,
            ));
        }

        return $this->option('fail-on-breach') === true ? self::FAILURE : self::SUCCESS;
    }

    private function renderTable(ReconciliationReport $report): void
    {
        $this->table(
            ['day', 'tracked', 'exported', 'delta', 'delta %'],
            array_map(fn (ReconciliationRow $row): array => [
                $row->day->toDateString(),
                $this->formatUsd($row->trackedMicros),
                $this->formatUsd($row->exportedMicros),
                $this->formatUsd($row->deltaMicros),
                sprintf('%.2f%%', $row->deltaPercent),
            ], $report->rows),
        );
    }

    private function renderTotals(ReconciliationReport $report): void
    {
        $this->line(sprintf(
            'Totals: tracked %s, exported %s, delta %s (%.2f%%)',
            $this->formatUsd($report->trackedTotalMicros),
            $this->formatUsd($report->exportedTotalMicros),
            $this->formatUsd($report->deltaTotalMicros),
            $report->deltaPercent,
        ));
    }

    private function parseDateOption(string $name): ?CarbonImmutable
    {
        $value = $this->option($name);

        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) !== 1) {
            return null;
        }

        $timezone = config('app.timezone');
        $tz = is_string($timezone) && $timezone !== '' ? $timezone : 'UTC';

        try {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $value, $tz);
            $errors = CarbonImmutable::getLastErrors();
            if (! $date instanceof CarbonImmutable
                || ($errors !== false && (($errors['warning_count'] ?? 0) > 0 || ($errors['error_count'] ?? 0) > 0))
                || $date->format('Y-m-d') !== $value) {
                return null;
            }

            return $date->startOfDay();
        } catch (InvalidFormatException) {
            return null;
        }
    }

    private function formatUsd(int $micros): string
    {
        $sign = $micros < 0 ? '-' : '';
        $rounded = bcdiv(bcadd((string) abs($micros), '50'), '100', 0);

        return $sign.'$'.bcdiv($rounded, '10000', 4);
    }
}
