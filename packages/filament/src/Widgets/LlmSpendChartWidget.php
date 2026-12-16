<?php

declare(strict_types=1);

namespace ControLlm\Filament\Widgets;

use Carbon\CarbonImmutable;
use ControLlm\Contracts\Billing\UsageSource;
use ControLlm\Domain\Dto\Reporting\UsageQuery;
use ControLlm\Domain\Dto\Reporting\UsageReport;
use ControLlm\Domain\Dto\Reporting\UsageRow;
use ControLlm\Filament\Internal\ControLlmSurfaceGate;
use Filament\Widgets\ChartWidget;
use Illuminate\Support\Collection;
use Override;
use Packman\Attributes\Api;

/**
 * Daily LLM spend chart backed by UsageSource::usage().
 */
#[Api(since: '1.0')]
final class LlmSpendChartWidget extends ChartWidget
{
    #[Override]
    public ?string $filter = '30';

    private ?UsageReport $cachedReport = null;

    #[Override]
    public static function canView(): bool
    {
        return ControLlmSurfaceGate::allows('spend_chart.view');
    }

    #[Override]
    public function getHeading(): string
    {
        return __('controllm::controllm.spend_widget.heading');
    }

    #[Override]
    protected function getType(): string
    {
        return 'line';
    }

    /** @return array<int, string> */
    #[Override]
    protected function getFilters(): array
    {
        return [
            '7' => self::label('controllm::controllm.spend_widget.days_7', '7 days'),
            '30' => self::label('controllm::controllm.spend_widget.days_30', '30 days'),
            '90' => self::label('controllm::controllm.spend_widget.days_90', '90 days'),
        ];
    }

    private static function label(string $key, string $fallback): string
    {
        $value = __($key);

        return is_string($value) ? $value : $fallback;
    }

    #[Override]
    public function getDescription(): string
    {
        $report = $this->report();
        $description = $report->signature->toLine();

        if ($report->beyondHorizon) {
            $description .= __('controllm::controllm.spend_widget.beyond_horizon');
        }

        return $description;
    }

    /**
     * @return array{datasets: list<array{label: string, data: list<float>}>, labels: list<string>}
     */
    #[Override]
    protected function getData(): array
    {
        /** @var Collection<int, UsageRow> $rows */
        $rows = collect($this->report()->rows)
            ->reject(static fn (UsageRow $row): bool => $row->billingMode === 'subscription_quota')
            ->values();

        $labels = array_values($rows
            ->pluck('day')
            ->filter()
            ->map(static fn (mixed $day): string => $day instanceof CarbonImmutable ? $day->toDateString() : '')
            ->filter()
            ->unique()
            ->sort()
            ->all());

        $series = $rows->groupBy(
            static fn (UsageRow $row): string => sprintf('%s · %s', $row->provider ?? '—', $row->model ?? '—'),
        );

        /** @var list<array{label: string, data: list<float>}> $datasets */
        $datasets = [];

        foreach ($series as $label => $seriesRows) {
            if (! is_string($label)) {
                continue;
            }

            /** @var Collection<int, UsageRow> $seriesRows */
            /** @var array<string, numeric-string> $costByDay */
            $costByDay = [];
            foreach ($seriesRows as $row) {
                if ($row->day !== null) {
                    $dayKey = $row->day->toDateString();
                    $costByDay[$dayKey] = bcadd($costByDay[$dayKey] ?? '0', (string) $row->costMicros, 0);
                }
            }

            $data = [];
            foreach ($labels as $day) {
                $micros = $costByDay[$day] ?? '0';
                $roundedMicros = bccomp($micros, '0', 0) >= 0
                    ? bcadd($micros, '50', 0)
                    : bcsub($micros, '50', 0);
                $data[] = (float) bcdiv($roundedMicros, '1000000', 4);
            }

            $datasets[] = ['label' => $label, 'data' => $data];
        }

        return [
            'datasets' => $datasets,
            'labels' => $labels,
        ];
    }

    private function report(): UsageReport
    {
        return $this->cachedReport ??= app(UsageSource::class)->usage($this->query());
    }

    private function query(): UsageQuery
    {
        $to = CarbonImmutable::now();
        $days = in_array((int) ($this->filter ?? '30'), [7, 30, 90], true)
            ? (int) ($this->filter ?? '30')
            : 30;

        return new UsageQuery(
            from: $to->subDays($days),
            to: $to,
            byDay: true,
            byProvider: true,
            byModel: true,
            byBillingMode: true,
        );
    }
}
