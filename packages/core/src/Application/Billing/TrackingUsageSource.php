<?php

declare(strict_types=1);

namespace ControLlm\Application\Billing;

use Carbon\CarbonImmutable;
use ControLlm\Contracts\Billing\UsageSource;
use ControLlm\Domain\Dto\Reporting\UsageQuery;
use ControLlm\Domain\Dto\Reporting\UsageReport;
use ControLlm\Domain\Dto\Reporting\UsageRow;
use ControLlm\Domain\Dto\Reporting\UsageSignature;
use ControLlm\Infrastructure\Repositories\LlmCallReadRepository;
use Override;
use Packman\Attributes\Api;

/**
 * Read-only physical-call usage source backed by the ControLlm ledger.
 */
#[Api(since: '1.0')]
final readonly class TrackingUsageSource implements UsageSource
{
    private const string SOURCE_ID = 'tracking';

    public function __construct(private LlmCallReadRepository $calls) {}

    #[Override]
    public function usage(UsageQuery $query): UsageReport
    {
        $signature = $this->signature();

        $rows = array_map(
            static fn (array $row): UsageRow => new UsageRow(
                day: $row['day'] === null ? null : CarbonImmutable::parse($row['day']),
                provider: $row['provider'],
                model: $row['model'],
                purpose: $row['purpose'],
                calls: $row['calls'],
                promptTokens: $row['prompt_tokens'],
                cachedTokens: $row['cached_tokens'],
                completionTokens: $row['completion_tokens'],
                costMicros: $row['cost_micros'],
                unknownCalls: $row['unknown_calls'],
                reservedMicros: $row['reserved_micros'],
                currency: $query->currency,
                thinkingTokens: $row['thinking_tokens'],
                cacheWrite30mTokens: $row['cache_write_30m_tokens'],
                cacheWrite12hTokens: $row['cache_write_12h_tokens'],
                billingMode: $row['billing_mode'],
            ),
            $this->calls->usageByAxes(from: $query->from, to: $query->to, axes: $query->axes(), currency: $query->currency),
        );

        return new UsageReport(
            rows: $rows,
            signature: $signature,
            beyondHorizon: false,
        );
    }

    private function signature(): UsageSignature
    {
        return new UsageSignature(
            self::SOURCE_ID,
            'provider ledger (known amounts; unknown usage/charge and open reserves tracked separately)',
            0,
            null,
            null,
            CarbonImmutable::now('UTC'),
        );
    }
}
