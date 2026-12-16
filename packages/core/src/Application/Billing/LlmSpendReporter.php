<?php

declare(strict_types=1);

namespace ControLlm\Application\Billing;

use Carbon\CarbonInterface;
use ControLlm\Contracts\Billing\UsageSource;
use ControLlm\Domain\Dto\Reporting\LlmSpendReport;
use ControLlm\Domain\Dto\Reporting\LlmSpendRow;
use ControLlm\Domain\Dto\Reporting\UsageQuery;
use ControLlm\Domain\Dto\Reporting\UsageRow;
use Illuminate\Support\Collection;
use LogicException;
use OverflowException;
use Packman\Attributes\Api;

/**
 * Aggregates known settled amounts and still-reserved exposure in a single explicit currency.
 */
#[Api(since: '1.0')]
final readonly class LlmSpendReporter
{
    public function __construct(private UsageSource $source) {}

    public function report(CarbonInterface $from, CarbonInterface $to, string $currency = 'USD'): LlmSpendReport
    {
        $report = $this->source->usage(new UsageQuery($from, $to, byProvider: true, byModel: true, byPurpose: true, currency: $currency, byBillingMode: true));
        $daily = $this->source->usage(new UsageQuery($from, $to, byDay: true, byProvider: true, byModel: true, currency: $currency, byBillingMode: true));
        foreach ([...$report->rows, ...$daily->rows] as $row) {
            if ($row->currency !== $currency) {
                throw new LogicException('Usage source returned a different currency.');
            }
        }
        /** @var Collection<int, LlmSpendRow> $rows */
        $rows = Collection::make($report->rows)->map(static function (UsageRow $row): LlmSpendRow {
            $isSubscription = $row->billingMode === 'subscription_quota';

            return new LlmSpendRow(
                provider: $row->provider ?? '',
                model: $row->model ?? '',
                purpose: $row->purpose ?? '',
                calls: $row->calls,
                promptTokens: $row->promptTokens,
                cachedTokens: $row->cachedTokens,
                completionTokens: $row->completionTokens,
                costMicros: $isSubscription ? 0 : $row->costMicros,
                savingsMicros: null,
                unknownCalls: $row->unknownCalls,
                reservedMicros: $isSubscription ? 0 : $row->reservedMicros,
                thinkingTokens: $row->thinkingTokens,
                cacheWrite30mTokens: $row->cacheWrite30mTokens,
                cacheWrite12hTokens: $row->cacheWrite12hTokens,
                billingMode: $row->billingMode,
            );
        });

        $isSubscriptionRow = static fn (LlmSpendRow $row): bool => $row->billingMode === 'subscription_quota';

        return new LlmSpendReport(
            $rows,
            $rows->reduce(static fn (int $total, LlmSpendRow $row): int => $isSubscriptionRow($row) ? $total : self::add($total, $row->costMicros), 0),
            null,
            $daily->rows,
            $report->signature,
            $report->beyondHorizon,
            $currency,
            $rows->reduce(static fn (int $total, LlmSpendRow $row): int => self::add($total, $row->unknownCalls), 0),
            $rows->reduce(static fn (int $total, LlmSpendRow $row): int => $isSubscriptionRow($row) ? $total : self::add($total, $row->reservedMicros), 0),
        );
    }

    private static function add(int $left, int $right): int
    {
        if ($left < 0 || $right < 0 || $right > PHP_INT_MAX - $left) {
            throw new OverflowException('Usage reporting exceeds bounded integer microcurrency format. Exact ledger facts remain available.');
        }

        return $left + $right;
    }
}
