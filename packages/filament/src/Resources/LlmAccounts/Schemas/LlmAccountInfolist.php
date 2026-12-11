<?php

declare(strict_types=1);

namespace ControLlm\Filament\Resources\LlmAccounts\Schemas;

use ControLlm\Database\SchemaTables;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\DB;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final class LlmAccountInfolist
{
    /** @return array{calls: int, input: int, cached: int, output: int, thinking: int} */
    private static function loadTokenStats(LlmAccount $record): array
    {
        $callsTable = SchemaTables::table('provider_calls');
        $resTable = SchemaTables::table('budget_reservations');
        $periodsTable = SchemaTables::table('budget_periods');

        $row = DB::table($callsTable.' as c')
            ->join($resTable.' as b', 'b.id', '=', 'c.reservation_id')
            ->join($periodsTable.' as p', 'p.id', '=', 'b.period_id')
            ->where('p.account_id', $record->budget_account_id)
            ->selectRaw("count(*) AS calls,
                coalesce(sum((c.usage->>'uncached_input')::bigint) FILTER (WHERE c.usage IS NOT NULL AND c.usage_status<>'unknown'), 0)::bigint AS uncached_input,
                coalesce(sum((c.usage->>'cached_input')::bigint) FILTER (WHERE c.usage IS NOT NULL AND c.usage_status<>'unknown'), 0)::bigint AS cached_input,
                coalesce(sum((c.usage->>'output')::bigint) FILTER (WHERE c.usage IS NOT NULL AND c.usage_status<>'unknown'), 0)::bigint AS output_tokens,
                coalesce(sum(coalesce((c.usage->>'thinking')::bigint, 0)) FILTER (WHERE c.usage IS NOT NULL AND c.usage_status<>'unknown'), 0)::bigint AS thinking_tokens")
            ->first();

        if ($row === null) {
            return ['calls' => 0, 'input' => 0, 'cached' => 0, 'output' => 0, 'thinking' => 0];
        }

        return [
            'calls' => is_numeric($row->calls ?? null) ? (int) $row->calls : 0,
            'input' => is_numeric($row->uncached_input ?? null) ? (int) $row->uncached_input : 0,
            'cached' => is_numeric($row->cached_input ?? null) ? (int) $row->cached_input : 0,
            'output' => is_numeric($row->output_tokens ?? null) ? (int) $row->output_tokens : 0,
            'thinking' => is_numeric($row->thinking_tokens ?? null) ? (int) $row->thinking_tokens : 0,
        ];
    }

    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Account Passport')
                    ->schema([
                        TextEntry::make('label')->label('Label'),
                        TextEntry::make('provider.code')->label('Provider'),
                        TextEntry::make('execution_via')
                            ->label('Channel')
                            ->formatStateUsing(static fn (?string $state): string => $state === null ? '—' : (LlmAccountForm::EXECUTION_VIA[$state] ?? $state))
                            ->badge(),
                        TextEntry::make('status')
                            ->label('Status')
                            ->formatStateUsing(static fn (?string $state): string => $state === null ? '—' : (LlmAccountForm::STATUSES[$state] ?? $state))
                            ->badge()
                            ->color(static fn (?string $state): string => match ($state) {
                                'active' => 'success',
                                'cooldown' => 'warning',
                                'disabled' => 'gray',
                                default => 'danger',
                            }),
                        TextEntry::make('billing_mode')
                            ->label('Billing mode')
                            ->formatStateUsing(static fn (?string $state): string => $state === null ? '—' : (LlmAccountForm::BILLING_MODES[$state] ?? $state))
                            ->badge(),
                        TextEntry::make('billing_tier')
                            ->label('Billing tier')
                            ->formatStateUsing(static fn (?string $state): string => $state === null ? '—' : (LlmAccountForm::ALLOWED_BILLING_TIERS[$state] ?? $state))
                            ->badge(),
                        TextEntry::make('budget_account_id')->label('Budget account'),
                        TextEntry::make('billing_group_id')->label('Billing group')->placeholder('—'),
                        TextEntry::make('credential_key')->label('Credential key')->placeholder('—'),
                        TextEntry::make('concurrency_summary')
                            ->label('Inflight / max slots')
                            ->state(static fn (LlmAccount $record): string => "{$record->active_inflight} / {$record->max_concurrency}"),
                        IconEntry::make('locally_enabled')->label('Locally enabled')->boolean(),
                        IconEntry::make('is_available_remote')->label('Available remotely')->boolean(),
                    ])
                    ->columns(3),

                Section::make('Actual Calls & Tokens')
                    ->schema([
                        TextEntry::make('stats_calls')
                            ->label('Total calls')
                            ->state(static fn (LlmAccount $record): string => number_format(self::loadTokenStats($record)['calls'], 0, '.', ' ')),
                        TextEntry::make('stats_input')
                            ->label('Input tokens (uncached)')
                            ->state(static fn (LlmAccount $record): string => number_format(self::loadTokenStats($record)['input'], 0, '.', ' ')),
                        TextEntry::make('stats_cached')
                            ->label('Cached tokens')
                            ->state(static fn (LlmAccount $record): string => number_format(self::loadTokenStats($record)['cached'], 0, '.', ' ')),
                        TextEntry::make('stats_output')
                            ->label('Output tokens')
                            ->state(static fn (LlmAccount $record): string => number_format(self::loadTokenStats($record)['output'], 0, '.', ' ')),
                        TextEntry::make('stats_thinking')
                            ->label('Thinking tokens')
                            ->state(static fn (LlmAccount $record): string => number_format(self::loadTokenStats($record)['thinking'], 0, '.', ' ')),
                        TextEntry::make('stats_total')
                            ->label('Total tokens')
                            ->state(static function (LlmAccount $record): string {
                                $s = self::loadTokenStats($record);

                                return number_format($s['input'] + $s['cached'] + $s['output'] + $s['thinking'], 0, '.', ' ');
                            })
                            ->badge(),
                    ])
                    ->columns(3),

                Section::make('Balance & Provider Billing')
                    ->schema([
                        TextEntry::make('provider_reported_spent_micros')
                            ->label('Provider-reported spend')
                            ->state(static function (LlmAccount $record): string {
                                if ($record->billing_mode === 'subscription_quota') {
                                    return '— (subscription)';
                                }

                                return $record->provider_reported_spent_micros === null
                                    ? '— (no billing sync)'
                                    : '$'.bcdiv((string) $record->provider_reported_spent_micros, '1000000', 4);
                            }),
                        TextEntry::make('provider_spend_synced_at')
                            ->label('Billing synced at')
                            ->dateTime()
                            ->placeholder('—'),
                        TextEntry::make('credit_deposited_micros')
                            ->label('Credit deposited')
                            ->state(static function (LlmAccount $record): string {
                                if ($record->billing_mode === 'subscription_quota') {
                                    return '— (subscription)';
                                }

                                return $record->credit_deposited_micros === null
                                    ? '—'
                                    : '$'.bcdiv((string) $record->credit_deposited_micros, '1000000', 2);
                            }),
                        TextEntry::make('estimated_remaining')
                            ->label('Estimated remaining')
                            ->state(static function (LlmAccount $record): string {
                                if ($record->billing_mode === 'subscription_quota') {
                                    return '— (subscription)';
                                }
                                $remaining = $record->estimatedRemainingMicros();

                                return $remaining === null ? '—' : '$'.bcdiv((string) $remaining, '1000000', 2);
                            })
                            ->badge()
                            ->color(static fn (LlmAccount $record): string => $record->billing_mode === 'subscription_quota' ? 'gray' : 'success'),
                        TextEntry::make('ledger_spent_micros')
                            ->label('Ledger accrued')
                            ->state(static fn (LlmAccount $record): string => $record->billing_mode === 'subscription_quota'
                                ? '— (subscription)'
                                : '$'.bcdiv((string) ($record->ledger_spent_micros ?? 0), '1000000', 4)),
                        TextEntry::make('ledger_reserved_micros')
                            ->label('Reserved (in-flight / unknown)')
                            ->state(static fn (LlmAccount $record): string => $record->billing_mode === 'subscription_quota'
                                ? '— (subscription)'
                                : '$'.bcdiv((string) ($record->ledger_reserved_micros ?? 0), '1000000', 4)),
                        TextEntry::make('daily_budget_micros')
                            ->label('Daily limit')
                            ->formatStateUsing(static fn (?int $state): string => $state === null ? '—' : '$'.bcdiv((string) $state, '1000000', 2)),
                        TextEntry::make('ten_min_spend_guard_micros')
                            ->label('10-min guard')
                            ->formatStateUsing(static fn (?int $state): string => $state === null ? '—' : '$'.bcdiv((string) $state, '1000000', 2)),
                        TextEntry::make('balance_exhausted_at')
                            ->label('Balance exhausted at')
                            ->dateTime()
                            ->placeholder('—'),
                        TextEntry::make('status_reason')
                            ->label('Last status reason')
                            ->placeholder('—')
                            ->columnSpanFull(),
                    ])
                    ->columns(3),
            ]);
    }
}
