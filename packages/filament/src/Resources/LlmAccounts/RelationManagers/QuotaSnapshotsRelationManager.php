<?php

declare(strict_types=1);

namespace ControLlm\Filament\Resources\LlmAccounts\RelationManagers;

use ControLlm\Filament\Internal\ControLlmSurfaceGate;
use ControLlm\Infrastructure\Eloquent\LlmAccountQuotaSnapshot;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Override;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final class QuotaSnapshotsRelationManager extends RelationManager
{
    protected static string $relationship = 'quotaSnapshots';

    #[Override]
    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('controllm::controllm.ui.quotas');
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return ControLlmSurfaceGate::allows('llm_account.view', $ownerRecord);
    }

    /**
     * @param  Model|array<string, mixed>  $record
     */
    #[Override]
    public function getTableRecordKey(Model|array $record): string
    {
        if ($record instanceof LlmAccountQuotaSnapshot) {
            return $record->account_id.':'.$record->quota_group;
        }

        if (is_array($record)) {
            $accountId = is_scalar($record['account_id'] ?? null) ? (string) $record['account_id'] : '';
            $quotaGroup = is_scalar($record['quota_group'] ?? null) ? (string) $record['quota_group'] : '';

            return $accountId.':'.$quotaGroup;
        }

        $key = $record->getKey();

        return is_scalar($key) ? (string) $key : '';
    }

    #[Override]
    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('quota_group')
            ->modifyQueryUsing(static function (Builder $query): Builder {
                $query->with('account');
                $query->getQuery()->orderByDesc('synced_at')->orderBy('quota_group');

                return $query;
            })
            ->columns([
                TextColumn::make('quota_group')
                    ->label(__('controllm::controllm.ui.quota_group'))
                    ->badge(),
                TextColumn::make('window_5h_state')
                    ->label(__('controllm::controllm.ui.5h_window'))
                    ->formatStateUsing(static function (?string $state, LlmAccountQuotaSnapshot $record): string {
                        if ($record->window_5h_used_fraction !== null) {
                            return sprintf('%.1f%% (%s)', $record->window_5h_used_fraction * 100, $state ?? 'unknown');
                        }

                        return $state ?? 'unknown';
                    })
                    ->badge()
                    ->color(static fn (LlmAccountQuotaSnapshot $record): string => match (true) {
                        ($record->window_5h_used_fraction ?? 0.0) >= 0.94 => 'danger',
                        ($record->window_5h_used_fraction ?? 0.0) >= 0.80 => 'warning',
                        default => 'success',
                    }),
                TextColumn::make('window_5h_resets_at')
                    ->label(__('controllm::controllm.ui.5h_reset'))
                    ->dateTime()
                    ->placeholder('—'),
                TextColumn::make('window_7d_state')
                    ->label(__('controllm::controllm.ui.7d_window'))
                    ->formatStateUsing(static function (?string $state, LlmAccountQuotaSnapshot $record): string {
                        if ($record->window_7d_used_fraction !== null) {
                            return sprintf('%.1f%% (%s)', $record->window_7d_used_fraction * 100, $state ?? 'unknown');
                        }

                        return $state ?? 'unknown';
                    })
                    ->badge()
                    ->color(static fn (LlmAccountQuotaSnapshot $record): string => match (true) {
                        ($record->window_7d_used_fraction ?? 0.0) >= 0.96 => 'danger',
                        ($record->window_7d_used_fraction ?? 0.0) >= 0.85 => 'warning',
                        default => 'success',
                    }),
                TextColumn::make('window_7d_resets_at')
                    ->label(__('controllm::controllm.ui.7d_reset'))
                    ->dateTime()
                    ->placeholder('—'),
                TextColumn::make('daily_budget_summary')
                    ->label(__('controllm::controllm.ui.daily_budget'))
                    ->state(static function (LlmAccountQuotaSnapshot $record): string {
                        if ($record->account->billing_mode === 'subscription_quota') {
                            return '— (подписка)';
                        }
                        if ($record->daily_budget_used_micros === null && $record->daily_budget_limit_micros === null) {
                            return '—';
                        }
                        $used = '$'.bcdiv((string) ($record->daily_budget_used_micros ?? 0), '1000000', 2);
                        $limit = $record->daily_budget_limit_micros === null
                            ? '∞'
                            : '$'.bcdiv((string) $record->daily_budget_limit_micros, '1000000', 2);

                        return "{$used} / {$limit}";
                    })
                    ->visibleFrom('md'),
                TextColumn::make('probed_at')
                    ->label(__('controllm::controllm.ui.probed'))
                    ->dateTime()
                    ->placeholder('—')
                    ->visibleFrom('md'),
                TextColumn::make('synced_at')
                    ->label(__('controllm::controllm.ui.synced'))
                    ->dateTime(),
            ]);
    }
}
