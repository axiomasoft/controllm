<?php

declare(strict_types=1);

namespace ControLlm\Filament\Resources\ExecutionTargets;

use ControLlm\Filament\ControLlmPlugin;
use ControLlm\Filament\Internal\ControLlmSurfaceGate;
use ControLlm\Filament\Internal\OptionLabels;
use ControLlm\Filament\Resources\ExecutionTargets\Pages\ListExecutionTargets;
use ControLlm\Filament\Resources\LlmModels\Schemas\LlmModelForm;
use ControLlm\Infrastructure\Eloquent\ExecutionTarget;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Override;
use Packman\Attributes\Api;
use UnitEnum;

#[Api(since: '1.0')]
final class ExecutionTargetResource extends Resource
{
    protected static ?string $slug = 'ai/execution-targets';

    protected static ?string $model = ExecutionTarget::class;

    protected static ?int $navigationSort = 40;

    #[Override]
    public static function getModelLabel(): string
    {
        return __('controllm::controllm.ui.resource_execution_target');
    }

    #[Override]
    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return ControLlmPlugin::get()->getNavigationGroup();
    }

    #[Override]
    public static function getNavigationLabel(): string
    {
        return __('controllm::controllm.execution_targets.navigation_label');
    }

    #[Override]
    public static function getPluralModelLabel(): string
    {
        return __('controllm::controllm.execution_targets.plural_label');
    }

    #[Override]
    public static function canViewAny(): bool
    {
        return ControLlmSurfaceGate::allows('execution_target.viewAny');
    }

    #[Override]
    public static function canEdit(Model $record): bool
    {
        return ControLlmSurfaceGate::allows('execution_target.update', $record);
    }

    #[Override]
    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(static fn (Builder $query): Builder => $query->with(['account.provider', 'model']))
            ->columns([
                TextColumn::make('model.display_name')
                    ->label(__('controllm::controllm.execution_targets.model'))
                    ->description(static fn (ExecutionTarget $target): string => $target->remote_model_id)
                    ->searchable(query: static function (Builder $query, string $search): void {
                        $query->where('remote_model_id', 'ilike', "%{$search}%")
                            ->orWhereHas('model', static function (Builder $mq) use ($search): void {
                                $mq->where('display_name', 'ilike', "%{$search}%");
                            });
                    }),
                TextColumn::make('account.remote_provider')
                    ->label(__('controllm::controllm.execution_targets.provider'))
                    ->state(static fn (ExecutionTarget $record): string => $record->account === null
                        ? '—'
                        : ($record->account->remote_provider ?? $record->account->provider->code))
                    ->badge(),
                TextColumn::make('account.label')
                    ->label(__('controllm::controllm.execution_targets.account'))
                    ->searchable(query: static function (Builder $query, string $search): void {
                        $query->whereHas('account', static function (Builder $aq) use ($search): void {
                            $aq->where('label', 'ilike', "%{$search}%");
                        });
                    }),
                IconColumn::make('locally_enabled')
                    ->label(__('controllm::controllm.execution_targets.locally_enabled'))
                    ->boolean(),
                IconColumn::make('is_available_remote')
                    ->label(__('controllm::controllm.execution_targets.available_remote'))
                    ->boolean(),
                TextColumn::make('availability')
                    ->label(__('controllm::controllm.execution_targets.availability'))
                    ->badge()
                    ->formatStateUsing(static fn (string $state): string => match ($state) {
                        'ready' => __('controllm::controllm.execution_targets.states.ready'),
                        'cooldown' => __('controllm::controllm.execution_targets.states.cooldown'),
                        'disabled' => __('controllm::controllm.execution_targets.states.disabled'),
                        'auth_expired' => __('controllm::controllm.execution_targets.states.auth_expired'),
                        'balance_exhausted' => __('controllm::controllm.execution_targets.states.balance_exhausted'),
                        'quota_exhausted' => __('controllm::controllm.execution_targets.states.quota_exhausted'),
                        default => $state,
                    }),
                TextColumn::make('account.remote_connection_id')
                    ->label(__('controllm::controllm.execution_targets.connection'))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('allowed_efforts')
                    ->label(__('controllm::controllm.execution_targets.allowed_efforts'))
                    ->formatStateUsing(static fn (string $state): string => OptionLabels::label($state, LlmModelForm::EFFORTS[$state] ?? $state))
                    ->badge()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('synced_at')
                    ->label(__('controllm::controllm.execution_targets.synced_at'))
                    ->dateTime()
                    ->sortable(),
            ])
            ->recordActions([
                EditAction::make()
                    ->label(__('controllm::controllm.execution_targets.edit_availability'))
                    ->schema([
                        Toggle::make('locally_enabled')
                            ->label(__('controllm::controllm.execution_targets.locally_enabled')),
                    ])
                    ->using(static function (ExecutionTarget $record, array $data): void {
                        abort_unless(static::canEdit($record), 403);
                        $record->locally_enabled = (bool) ($data['locally_enabled'] ?? false);
                        $record->save();
                    }),
            ])
            ->defaultSort('priority');
    }

    /** @return array<string, PageRegistration> */
    #[Override]
    public static function getPages(): array
    {
        return ['index' => ListExecutionTargets::route('/')];
    }
}
