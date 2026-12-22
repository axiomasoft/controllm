<?php

declare(strict_types=1);

namespace ControLlm\Filament\Resources\LlmAccounts\Tables;

use ControLlm\Configuration\ControLlmOptions;
use ControLlm\Database\SchemaTables;
use ControLlm\Filament\Internal\OptionLabels;
use ControLlm\Filament\Resources\LlmAccounts\Actions\ActivateLlmAccountUiAction;
use ControLlm\Filament\Resources\LlmAccounts\Actions\RecordAccountTopUpUiAction;
use ControLlm\Filament\Resources\LlmAccounts\Schemas\LlmAccountForm;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use ControLlm\Infrastructure\Eloquent\LlmAccountQuotaSnapshot;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final class LlmAccountsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(static function (Builder $query): Builder {
                $connectionName = $query->getModel()->getConnectionName() ?? app(ControLlmOptions::class)->connection;
                $db = DB::connection($connectionName);
                $accountsTable = SchemaTables::table('accounts', $db);
                $requestsTable = SchemaTables::table('provider_requests', $db);
                $callsTable = SchemaTables::table('provider_calls', $db);
                $resTable = SchemaTables::table('budget_reservations', $db);
                $periodsTable = SchemaTables::table('budget_periods', $db);

                $usage = $db->table($callsTable.' as c')
                    ->join($requestsTable.' as q', 'q.logical_request_id', '=', 'c.logical_request_id')
                    ->join($resTable.' as b', 'b.id', '=', 'c.reservation_id')
                    ->join($periodsTable.' as p', 'p.id', '=', 'b.period_id')
                    ->whereRaw("c.outcome IS DISTINCT FROM 'not_sent'")
                    ->where(static function (QueryBuilder $w) use ($accountsTable): void {
                        $w->whereColumn(
                            $w->raw("CASE WHEN (q.context_json->>'catalog_account_id') ~ '^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$' THEN (q.context_json->>'catalog_account_id')::uuid END"),
                            '=',
                            $accountsTable.'.id',
                        )->orWhere(static function (QueryBuilder $fallback) use ($accountsTable): void {
                            $fallback->whereRaw("q.context_json->>'catalog_account_id' IS NULL")
                                ->whereColumn('p.account_id', '=', $accountsTable.'.budget_account_id');
                        });
                    })
                    ->selectRaw("count(*) AS total_calls,
                        coalesce(sum((c.usage->>'uncached_input')::bigint + (c.usage->>'cached_input')::bigint) FILTER (WHERE c.usage IS NOT NULL AND c.usage_status<>'unknown'), 0)::bigint AS total_input_tokens,
                        coalesce(sum((c.usage->>'output')::bigint + coalesce((c.usage->>'thinking')::bigint, 0)) FILTER (WHERE c.usage IS NOT NULL AND c.usage_status<>'unknown'), 0)::bigint AS total_output_tokens");

                $query->with(['provider', 'quotaSnapshots']);
                $query->getQuery()
                    ->leftJoinLateral($usage, 'account_usage')
                    ->select($accountsTable.'.*', 'account_usage.total_calls', 'account_usage.total_input_tokens', 'account_usage.total_output_tokens');

                return $query;
            })
            ->defaultSort('label')
            ->columns([
                TextColumn::make('label')
                    ->label(__('controllm::controllm.ui.account'))
                    ->searchable()
                    ->sortable()
                    ->description(static fn (LlmAccount $record): string => $record->budget_account_id),
                TextColumn::make('provider.code')
                    ->label(__('controllm::controllm.ui.provider'))
                    ->badge()
                    ->sortable(),
                TextColumn::make('execution_via')
                    ->label(__('controllm::controllm.ui.channel'))
                    ->formatStateUsing(static fn (?string $state): string => $state === null ? '—' : (OptionLabels::label($state, LlmAccountForm::EXECUTION_VIA[$state] ?? $state)))
                    ->badge()
                    ->visibleFrom('md'),
                TextColumn::make('status')
                    ->label(__('controllm::controllm.ui.status'))
                    ->formatStateUsing(static fn (?string $state): string => $state === null ? '—' : (OptionLabels::label($state, LlmAccountForm::STATUSES[$state] ?? $state)))
                    ->badge()
                    ->color(static fn (?string $state): string => match ($state) {
                        'active' => 'success',
                        'cooldown' => 'warning',
                        'disabled' => 'gray',
                        default => 'danger',
                    })
                    ->sortable(),
                TextColumn::make('estimated_remaining')
                    ->label(__('controllm::controllm.ui.balance_quota'))
                    ->state(static function (LlmAccount $record): string {
                        if ($record->billing_mode === 'subscription_quota') {
                            /** @var LlmAccountQuotaSnapshot|null $snapshot */
                            $snapshot = $record->quotaSnapshots->sortByDesc('synced_at')->first();
                            if ($snapshot === null) {
                                return '— (subscription)';
                            }

                            $w5 = $snapshot->window_5h_used_fraction !== null
                                ? sprintf('%.0f%%', $snapshot->window_5h_used_fraction * 100)
                                : $snapshot->window_5h_state;
                            $w7 = $snapshot->window_7d_used_fraction !== null
                                ? sprintf('%.0f%%', $snapshot->window_7d_used_fraction * 100)
                                : $snapshot->window_7d_state;

                            return __('controllm::controllm.ui.subscription', ['short' => $w5, 'long' => $w7]);
                        }

                        if ($record->provider_reported_spent_micros !== null) {
                            $spent = '$'.bcdiv((string) $record->provider_reported_spent_micros, '1000000', 2);
                            $remaining = $record->estimatedRemainingMicros();

                            return $remaining === null
                                ? __('controllm::controllm.ui.spent', ['spent' => $spent])
                                : __('controllm::controllm.ui.remaining', ['balance' => bcdiv((string) $remaining, '1000000', 2), 'spent' => $spent]);
                        }

                        $remaining = $record->estimatedRemainingMicros();

                        return $remaining === null ? '— (no API billing)' : '$'.bcdiv((string) $remaining, '1000000', 2);
                    }),
                TextColumn::make('usage_tokens')
                    ->label(__('controllm::controllm.ui.calls_tokens'))
                    ->state(static function (LlmAccount $record): string {
                        $rawCalls = $record->getAttribute('total_calls');
                        $rawIn = $record->getAttribute('total_input_tokens');
                        $rawOut = $record->getAttribute('total_output_tokens');
                        $calls = is_numeric($rawCalls) ? (int) $rawCalls : 0;
                        $inTok = is_numeric($rawIn) ? (int) $rawIn : 0;
                        $outTok = is_numeric($rawOut) ? (int) $rawOut : 0;
                        if ($calls === 0) {
                            return '0 calls';
                        }

                        return sprintf('%d · in %s / out %s', $calls, number_format($inTok, 0, '.', ' '), number_format($outTok, 0, '.', ' '));
                    })
                    ->visibleFrom('md'),
                TextColumn::make('concurrency')
                    ->label(__('controllm::controllm.ui.slots'))
                    ->state(static fn (LlmAccount $record): string => "{$record->active_inflight}/{$record->max_concurrency}")
                    ->visibleFrom('md'),
                IconColumn::make('locally_enabled')
                    ->label(__('controllm::controllm.ui.enabled'))
                    ->boolean(),
                IconColumn::make('is_available_remote')
                    ->label(__('controllm::controllm.ui.remote'))
                    ->boolean()
                    ->visibleFrom('lg'),
                TextColumn::make('last_synced_at')
                    ->label(__('controllm::controllm.ui.synced'))
                    ->dateTime()
                    ->placeholder('—')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('execution_via')
                    ->label(__('controllm::controllm.ui.channel'))
                    ->options(OptionLabels::translate(LlmAccountForm::EXECUTION_VIA)),
                SelectFilter::make('billing_mode')
                    ->label(__('controllm::controllm.ui.billing_mode'))
                    ->options(OptionLabels::translate(LlmAccountForm::BILLING_MODES)),
                SelectFilter::make('status')
                    ->label(__('controllm::controllm.ui.status'))
                    ->options(OptionLabels::translate(LlmAccountForm::STATUSES)),
                TernaryFilter::make('locally_enabled')
                    ->label(__('controllm::controllm.ui.locally_enabled')),
            ])
            ->recordActions([
                ActivateLlmAccountUiAction::make(),
                RecordAccountTopUpUiAction::make(),
                ViewAction::make(),
                EditAction::make(),
            ]);
    }
}
