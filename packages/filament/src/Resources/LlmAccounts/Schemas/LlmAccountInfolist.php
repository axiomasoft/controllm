<?php

declare(strict_types=1);

namespace ControLlm\Filament\Resources\LlmAccounts\Schemas;

use ControLlm\Configuration\ControLlmOptions;
use ControLlm\Database\SchemaTables;
use ControLlm\Filament\Internal\OptionLabels;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Packman\Attributes\Api;
use WeakMap;

#[Api(since: '1.0')]
final class LlmAccountInfolist
{
    /** @var WeakMap<LlmAccount, array{calls: int, input: int, cached: int, output: int, thinking: int}>|null */
    private static ?WeakMap $statsCache = null;

    /** @return array{calls: int, input: int, cached: int, output: int, thinking: int} */
    private static function loadTokenStats(LlmAccount $record): array
    {
        self::$statsCache ??= new WeakMap;
        if (isset(self::$statsCache[$record])) {
            return self::$statsCache[$record];
        }

        $connectionName = $record->getConnectionName() ?? app(ControLlmOptions::class)->connection;
        $db = DB::connection($connectionName);
        $requestsTable = SchemaTables::table('provider_requests', $db);
        $callsTable = SchemaTables::table('provider_calls', $db);
        $resTable = SchemaTables::table('budget_reservations', $db);
        $periodsTable = SchemaTables::table('budget_periods', $db);

        $row = $db->table($callsTable.' as c')
            ->join($requestsTable.' as q', 'q.logical_request_id', '=', 'c.logical_request_id')
            ->join($resTable.' as b', 'b.id', '=', 'c.reservation_id')
            ->join($periodsTable.' as p', 'p.id', '=', 'b.period_id')
            ->whereRaw("c.outcome IS DISTINCT FROM 'not_sent'")
            ->where(static function (QueryBuilder $query) use ($record): void {
                $query->whereRaw("q.context_json->>'catalog_account_id' = ?", [$record->id])
                    ->orWhere(static function (QueryBuilder $fallback) use ($record): void {
                        $fallback->whereRaw("q.context_json->>'catalog_account_id' IS NULL")
                            ->where('p.account_id', $record->budget_account_id);
                    });
            })
            ->selectRaw("count(*) AS calls,
                coalesce(sum((c.usage->>'uncached_input')::bigint) FILTER (WHERE c.usage IS NOT NULL AND c.usage_status<>'unknown'), 0)::bigint AS uncached_input,
                coalesce(sum((c.usage->>'cached_input')::bigint) FILTER (WHERE c.usage IS NOT NULL AND c.usage_status<>'unknown'), 0)::bigint AS cached_input,
                coalesce(sum((c.usage->>'output')::bigint) FILTER (WHERE c.usage IS NOT NULL AND c.usage_status<>'unknown'), 0)::bigint AS output_tokens,
                coalesce(sum(coalesce((c.usage->>'thinking')::bigint, 0)) FILTER (WHERE c.usage IS NOT NULL AND c.usage_status<>'unknown'), 0)::bigint AS thinking_tokens")
            ->first();

        $stats = $row === null
            ? ['calls' => 0, 'input' => 0, 'cached' => 0, 'output' => 0, 'thinking' => 0]
            : [
                'calls' => is_numeric($row->calls ?? null) ? (int) $row->calls : 0,
                'input' => is_numeric($row->uncached_input ?? null) ? (int) $row->uncached_input : 0,
                'cached' => is_numeric($row->cached_input ?? null) ? (int) $row->cached_input : 0,
                'output' => is_numeric($row->output_tokens ?? null) ? (int) $row->output_tokens : 0,
                'thinking' => is_numeric($row->thinking_tokens ?? null) ? (int) $row->thinking_tokens : 0,
            ];

        self::$statsCache[$record] = $stats;

        return $stats;
    }

    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('controllm::controllm.ui.account_passport'))
                    ->schema([
                        TextEntry::make('label')->label(__('controllm::controllm.ui.label')),
                        TextEntry::make('provider.code')->label(__('controllm::controllm.ui.provider')),
                        TextEntry::make('execution_via')
                            ->label(__('controllm::controllm.ui.channel'))
                            ->formatStateUsing(static fn (?string $state): string => $state === null ? '—' : (OptionLabels::label($state, LlmAccountForm::EXECUTION_VIA[$state] ?? $state)))
                            ->badge(),
                        TextEntry::make('status')
                            ->label(__('controllm::controllm.ui.status'))
                            ->formatStateUsing(static fn (?string $state): string => $state === null ? '—' : (OptionLabels::label($state, LlmAccountForm::STATUSES[$state] ?? $state)))
                            ->badge()
                            ->color(static fn (?string $state): string => match ($state) {
                                'active' => 'success',
                                'cooldown' => 'warning',
                                'disabled' => 'gray',
                                default => 'danger',
                            }),
                        TextEntry::make('billing_mode')
                            ->label(__('controllm::controllm.ui.billing_mode'))
                            ->formatStateUsing(static fn (?string $state): string => $state === null ? '—' : (OptionLabels::label($state, LlmAccountForm::BILLING_MODES[$state] ?? $state)))
                            ->badge(),
                        TextEntry::make('billing_tier')
                            ->label(__('controllm::controllm.ui.billing_tier'))
                            ->formatStateUsing(static fn (?string $state): string => $state === null ? '—' : (OptionLabels::label($state, LlmAccountForm::ALLOWED_BILLING_TIERS[$state] ?? $state)))
                            ->badge(),
                        TextEntry::make('budget_account_id')->label(__('controllm::controllm.ui.budget_account')),
                        TextEntry::make('billing_group_id')->label(__('controllm::controllm.ui.billing_group'))->placeholder('—'),
                        TextEntry::make('credential_key')->label(__('controllm::controllm.ui.credential_key'))->placeholder('—'),
                        TextEntry::make('concurrency_summary')
                            ->label(__('controllm::controllm.ui.inflight_max_slots'))
                            ->state(static fn (LlmAccount $record): string => "{$record->active_inflight} / {$record->max_concurrency}"),
                        IconEntry::make('locally_enabled')->label(__('controllm::controllm.ui.locally_enabled'))->boolean(),
                        IconEntry::make('is_available_remote')->label(__('controllm::controllm.ui.available_remotely'))->boolean(),
                    ])
                    ->columns(3),

                Section::make(__('controllm::controllm.ui.actual_calls_tokens'))
                    ->schema([
                        TextEntry::make('stats_calls')
                            ->label(__('controllm::controllm.ui.total_calls'))
                            ->state(static fn (LlmAccount $record): string => number_format(self::loadTokenStats($record)['calls'], 0, '.', ' ')),
                        TextEntry::make('stats_input')
                            ->label(__('controllm::controllm.ui.input_tokens_uncached'))
                            ->state(static fn (LlmAccount $record): string => number_format(self::loadTokenStats($record)['input'], 0, '.', ' ')),
                        TextEntry::make('stats_cached')
                            ->label(__('controllm::controllm.ui.cached_tokens'))
                            ->state(static fn (LlmAccount $record): string => number_format(self::loadTokenStats($record)['cached'], 0, '.', ' ')),
                        TextEntry::make('stats_output')
                            ->label(__('controllm::controllm.ui.output_tokens'))
                            ->state(static fn (LlmAccount $record): string => number_format(self::loadTokenStats($record)['output'], 0, '.', ' ')),
                        TextEntry::make('stats_thinking')
                            ->label(__('controllm::controllm.ui.thinking_tokens'))
                            ->state(static fn (LlmAccount $record): string => number_format(self::loadTokenStats($record)['thinking'], 0, '.', ' ')),
                        TextEntry::make('stats_total')
                            ->label(__('controllm::controllm.ui.total_tokens'))
                            ->state(static function (LlmAccount $record): string {
                                $s = self::loadTokenStats($record);

                                return number_format($s['input'] + $s['cached'] + $s['output'] + $s['thinking'], 0, '.', ' ');
                            })
                            ->badge(),
                    ])
                    ->columns(3),

                Section::make(__('controllm::controllm.ui.balance_provider_billing'))
                    ->schema([
                        TextEntry::make('provider_reported_spent_micros')
                            ->label(__('controllm::controllm.ui.provider_reported_spend'))
                            ->state(static function (LlmAccount $record): string {
                                if ($record->billing_mode === 'subscription_quota') {
                                    return '— (подписка)';
                                }

                                return $record->provider_reported_spent_micros === null
                                    ? '— (no billing sync)'
                                    : '$'.bcdiv((string) $record->provider_reported_spent_micros, '1000000', 4);
                            }),
                        TextEntry::make('provider_spend_synced_at')
                            ->label(__('controllm::controllm.ui.billing_synced_at'))
                            ->dateTime()
                            ->placeholder('—'),
                        TextEntry::make('credit_deposited_micros')
                            ->label(__('controllm::controllm.ui.credit_deposited'))
                            ->state(static function (LlmAccount $record): string {
                                if ($record->billing_mode === 'subscription_quota') {
                                    return '— (подписка)';
                                }

                                return $record->credit_deposited_micros === null
                                    ? '—'
                                    : '$'.bcdiv((string) $record->credit_deposited_micros, '1000000', 2);
                            }),
                        TextEntry::make('estimated_remaining')
                            ->label(__('controllm::controllm.ui.estimated_remaining'))
                            ->state(static function (LlmAccount $record): string {
                                if ($record->billing_mode === 'subscription_quota') {
                                    return '— (подписка)';
                                }
                                $remaining = $record->estimatedRemainingMicros();

                                return $remaining === null ? '—' : '$'.bcdiv((string) $remaining, '1000000', 2);
                            })
                            ->badge()
                            ->color(static fn (LlmAccount $record): string => $record->billing_mode === 'subscription_quota' ? 'gray' : 'success'),
                        TextEntry::make('ledger_spent_micros')
                            ->label(__('controllm::controllm.ui.ledger_accrued'))
                            ->state(static fn (LlmAccount $record): string => $record->billing_mode === 'subscription_quota'
                                ? '— (подписка)'
                                : '$'.bcdiv((string) ($record->ledger_spent_micros ?? 0), '1000000', 4)),
                        TextEntry::make('ledger_reserved_micros')
                            ->label(__('controllm::controllm.ui.reserved_in_flight_unknown'))
                            ->state(static fn (LlmAccount $record): string => $record->billing_mode === 'subscription_quota'
                                ? '— (подписка)'
                                : '$'.bcdiv((string) ($record->ledger_reserved_micros ?? 0), '1000000', 4)),
                        TextEntry::make('daily_budget_micros')
                            ->label(__('controllm::controllm.ui.daily_limit'))
                            ->state(static function (LlmAccount $record): string {
                                if ($record->billing_mode === 'subscription_quota') {
                                    return '— (подписка)';
                                }

                                return $record->daily_budget_micros === null
                                    ? '—'
                                    : '$'.bcdiv((string) $record->daily_budget_micros, '1000000', 2);
                            }),
                        TextEntry::make('ten_min_spend_guard_micros')
                            ->label(__('controllm::controllm.ui.10_min_guard'))
                            ->state(static function (LlmAccount $record): string {
                                if ($record->billing_mode === 'subscription_quota') {
                                    return '— (подписка)';
                                }

                                return $record->ten_min_spend_guard_micros === null
                                    ? '—'
                                    : '$'.bcdiv((string) $record->ten_min_spend_guard_micros, '1000000', 2);
                            }),
                        TextEntry::make('balance_exhausted_at')
                            ->label(__('controllm::controllm.ui.balance_exhausted_at'))
                            ->dateTime()
                            ->placeholder('—'),
                        TextEntry::make('status_reason')
                            ->label(__('controllm::controllm.ui.last_status_reason'))
                            ->placeholder('—')
                            ->columnSpanFull(),
                    ])
                    ->columns(3),
            ]);
    }
}
