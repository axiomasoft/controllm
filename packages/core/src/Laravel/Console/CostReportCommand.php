<?php

declare(strict_types=1);

namespace ControLlm\Laravel\Console;

use Carbon\CarbonImmutable;
use ControLlm\Application\Billing\BudgetGuardPolicy;
use ControLlm\Application\Billing\LlmSpendReporter;
use ControLlm\Application\Billing\ReportMoney;
use ControLlm\Contracts\Settings\RoutingSettingsProvider;
use ControLlm\Domain\Dto\Reporting\UsageRow;
use Illuminate\Console\Command;
use LogicException;
use Override;
use Packman\Attributes\Api;
use Symfony\Component\Console\Attribute\AsCommand;
use UnexpectedValueException;

/**
 * Reports settled provider ledger costs, unknown calls, and retained reserves.
 */
#[Api(since: '1.0')]
#[AsCommand(name: 'llm:cost-report')]
final class CostReportCommand extends Command
{
    #[Override]
    protected $signature = 'llm:cost-report
        {--days=7 : Report window in days}
        {--currency=USD : Provider account currency (3-letter ISO)}';

    #[Override]
    protected $description = 'Report settled LLM costs and open financial reserves from the provider ledger';

    private string $currency = 'USD';

    public function handle(
        LlmSpendReporter $reporter,
        ?RoutingSettingsProvider $settings = null,
        BudgetGuardPolicy $budgetPolicy = new BudgetGuardPolicy,
    ): int {
        $rawDays = $this->option('days');
        $days = is_numeric($rawDays) ? max(1, (int) $rawDays) : 7;
        $to = CarbonImmutable::now();
        $since = $to->subDays($days);

        $currency = $this->option('currency');
        if (! is_string($currency) || preg_match('/^[A-Z]{3}$/D', $currency) !== 1) {
            $this->error('Currency must be a 3-letter uppercase ISO code.');

            return self::FAILURE;
        }
        $this->currency = $currency;
        $report = $reporter->report(from: $since, to: $to, currency: $currency);

        if ($report->rows->isEmpty()) {
            $this->info("No LLM calls found in the last {$days} days.");
            $this->line($report->signature->toLine());
            $this->warnBeyondHorizon($report->beyondHorizon, $report->signature->horizonMonths);

            return self::SUCCESS;
        }

        $rubPerUsd = $budgetPolicy->resolve($settings)['usd_to_rub_rate'];

        $this->table(
            ['provider', 'model', 'purpose', 'calls', 'prompt_tokens', 'cached_tokens', 'cache_write_tokens', 'completion_tokens', 'thinking_tokens', 'cost '.$currency, 'unknown usage/charge', 'reserved '.$currency],
            $report->rows->map(fn ($row): array => [
                $row->provider,
                $row->model,
                $row->purpose,
                $row->calls,
                $row->promptTokens,
                $row->cachedTokens,
                $row->cacheWrite30mTokens + $row->cacheWrite12hTokens,
                $row->completionTokens,
                $row->thinkingTokens,
                $row->billingMode === 'subscription_quota' ? '— (подписка)' : $this->formatAmount($row->costMicros),
                $row->unknownCalls,
                $row->billingMode === 'subscription_quota' ? '— (подписка)' : $this->formatAmount($row->reservedMicros),
            ])->all(),
        );

        $hasMeteredRows = $report->rows->contains(static fn ($row): bool => $row->billingMode !== 'subscription_quota');
        if ($hasMeteredRows) {
            $this->line(sprintf('Settled over %d d: %s', $days, $this->formatAmount($report->totalCostMicros)));
            if ($currency === 'USD') {
                $this->line(sprintf('%s at %.2f RUB/USD', $this->formatRub($report->totalCostMicros, $rubPerUsd), $rubPerUsd));
            }
        } else {
            $this->line(sprintf('Settled over %d d: — (подписка)', $days));
        }

        if ($hasMeteredRows) {
            if ($report->unknownCalls > 0 || $report->reservedMicros > 0) {
                $this->warn(sprintf(
                    'Unresolved usage/charge: %d; reserved exposure: %s.',
                    $report->unknownCalls,
                    $this->formatAmount($report->reservedMicros),
                ));
            }
        } elseif ($report->unknownCalls > 0) {
            $this->warn(sprintf(
                'Unresolved usage/charge: %d.',
                $report->unknownCalls,
            ));
        }

        $this->renderDaily($report->dailyRows);
        $this->line($report->signature->toLine());
        $this->warnBeyondHorizon($report->beyondHorizon, $report->signature->horizonMonths);

        return self::SUCCESS;
    }

    /**
     * @param  list<UsageRow>  $dailyRows
     */
    private function renderDaily(array $dailyRows): void
    {
        if ($dailyRows === []) {
            return;
        }

        $this->newLine();
        $this->line('Daily spend (timezone '.$this->timezone().'):');
        $this->table(
            ['day', 'provider', 'model', 'calls', 'cost '.$this->currency, 'unknown usage/charge', 'reserved '.$this->currency],
            array_map(fn (UsageRow $row): array => [
                $row->day?->toDateString(),
                $row->provider,
                $row->model,
                $row->calls,
                $row->billingMode === 'subscription_quota' ? '— (подписка)' : $this->formatAmount($row->costMicros),
                $row->unknownCalls,
                $row->billingMode === 'subscription_quota' ? '— (подписка)' : $this->formatAmount($row->reservedMicros),
            ], $dailyRows),
        );
    }

    private function warnBeyondHorizon(bool $beyondHorizon, ?int $horizonMonths): void
    {
        if (! $beyondHorizon) {
            return;
        }

        $this->warn(sprintf(
            'Requested window exceeds retention horizon (%d months); older partitions may be absent.',
            $horizonMonths ?? throw new LogicException('Retention cutoff is absent.'),
        ));
    }

    private function formatAmount(int $micros): string
    {
        return ReportMoney::format($micros, $this->currency);
    }

    private function formatRub(int $micros, float $rubPerUsd): string
    {
        if (! is_finite($rubPerUsd) || $rubPerUsd <= 0.0) {
            throw new UnexpectedValueException('usd_to_rub_rate must be a finite positive number.');
        }

        $rate = rtrim(rtrim(sprintf('%.8F', $rubPerUsd), '0'), '.');
        if ($rate === '' || ! is_numeric($rate) || bccomp($rate, '0', 8) <= 0) {
            throw new UnexpectedValueException('usd_to_rub_rate must be numeric.');
        }

        $rub = bcmul(num1: bcdiv(num1: (string) $micros, num2: '1000000', scale: 8), num2: $rate, scale: 8);
        $half = bccomp($rub, '0', 8) < 0 ? '-0.005' : '0.005';
        $rounded = bcdiv(bcadd($rub, $half, 8), '1', 2);

        return $rounded.' RUB';
    }

    private function timezone(): string
    {
        $timezone = config('app.timezone');

        return is_string($timezone) && $timezone !== '' ? $timezone : 'UTC';
    }
}
