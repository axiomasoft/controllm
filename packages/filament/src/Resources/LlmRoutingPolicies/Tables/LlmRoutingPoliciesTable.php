<?php

declare(strict_types=1);

namespace ControLlm\Filament\Resources\LlmRoutingPolicies\Tables;

use ControLlm\Filament\ControLlmPlugin;
use ControLlm\Filament\Internal\OptionLabels;
use ControLlm\Filament\Resources\LlmModels\Schemas\LlmModelForm;
use ControLlm\Filament\Resources\LlmRoutingPolicies\LlmRoutingPolicyResource;
use ControLlm\Filament\Resources\LlmRoutingPolicies\Schemas\LlmRoutingPolicyForm;
use ControLlm\Infrastructure\Eloquent\LlmModel;
use ControLlm\Infrastructure\Eloquent\LlmRoutingPolicy;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final class LlmRoutingPoliciesTable
{
    public static function configure(Table $table): Table
    {
        $extraActions = ControLlmPlugin::get()->getActionExtension()?->recordActionsFor(LlmRoutingPolicyResource::class) ?? [];

        return $table
            ->modifyQueryUsing(static fn (Builder $query): Builder => $query->with(['model', 'pinnedAccount']))
            ->defaultSort('priority')
            ->columns([
                TextColumn::make('scope_key')
                    ->label(__('controllm::controllm.ui.scope'))
                    ->badge()
                    ->sortable(),
                TextColumn::make('purpose')
                    ->label(__('controllm::controllm.ui.purpose'))
                    ->badge()
                    ->sortable(),
                TextColumn::make('complexity_tier')
                    ->label(__('controllm::controllm.ui.complexity_tier'))
                    ->formatStateUsing(static fn (?string $state): string => $state === null ? '—' : (OptionLabels::label($state)))
                    ->badge()
                    ->color(static fn (?string $state): string => match ($state) {
                        'triage' => 'gray',
                        'low' => 'info',
                        'medium' => 'warning',
                        'high' => 'danger',
                        default => 'gray',
                    })
                    ->sortable(),
                TextColumn::make('priority')
                    ->label(__('controllm::controllm.ui.priority'))
                    ->numeric()
                    ->sortable(),
                TextColumn::make('model.model_key')
                    ->label(__('controllm::controllm.ui.model'))
                    ->searchable()
                    ->description(static fn (LlmRoutingPolicy $record): string => $record->model->display_name),
                TextColumn::make('preferred_execution_via')
                    ->label(__('controllm::controllm.ui.channel'))
                    ->formatStateUsing(static fn (?string $state): string => $state === null ? __('controllm::controllm.ui.any') : (OptionLabels::label($state, LlmRoutingPolicyForm::EXECUTION_VIA[$state] ?? $state)))
                    ->badge()
                    ->visibleFrom('md'),
                TextColumn::make('input_mode')
                    ->label(__('controllm::controllm.ui.input_mode'))
                    ->formatStateUsing(static fn (?string $state): string => $state === null ? '—' : (OptionLabels::label($state, LlmRoutingPolicyForm::INPUT_MODES[$state] ?? $state)))
                    ->visibleFrom('lg'),
                TextColumn::make('effort')
                    ->label(__('controllm::controllm.ui.effort'))
                    ->formatStateUsing(static fn (string $state): string => OptionLabels::label($state, LlmModelForm::EFFORTS[$state] ?? $state))
                    ->placeholder(__('controllm::controllm.ui.default'))
                    ->badge()
                    ->visibleFrom('md'),
                TextColumn::make('pages_range')
                    ->label(__('controllm::controllm.ui.pages'))
                    ->state(static function (LlmRoutingPolicy $record): string {
                        $min = $record->minPages();
                        $max = $record->maxPages();
                        if ($min === null && $max === null) {
                            return __('controllm::controllm.ui.any');
                        }

                        return sprintf('%s–%s', $min ?? 1, $max ?? '∞');
                    })
                    ->visibleFrom('lg'),
                TextColumn::make('max_cost_usd_micros')
                    ->label(__('controllm::controllm.ui.cost_limit'))
                    ->formatStateUsing(static fn (mixed $state): string => is_numeric($state)
                        ? '$'.bcdiv((string) $state, '1000000', 2)
                        : '—')
                    ->visibleFrom('xl'),
                TextColumn::make('pinnedAccount.label')
                    ->label(__('controllm::controllm.ui.account'))
                    ->placeholder(__('controllm::controllm.ui.auto'))
                    ->toggleable(isToggledHiddenByDefault: true),
                IconColumn::make('criteria.requires_raw_pdf_vision')
                    ->label(__('controllm::controllm.ui.pdf_vision'))
                    ->boolean()
                    ->toggleable(isToggledHiddenByDefault: true),
                IconColumn::make('is_active')
                    ->label(__('controllm::controllm.ui.active'))
                    ->boolean()
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('scope_key')
                    ->label(__('controllm::controllm.ui.scope'))
                    ->options(static function (): array {
                        $query = LlmRoutingPolicy::query();
                        $query->getQuery()->distinct()->orderBy('scope_key');

                        return $query->pluck('scope_key', 'scope_key')->all();
                    }),
                SelectFilter::make('purpose')
                    ->label(__('controllm::controllm.ui.purpose'))
                    ->options(static function (): array {
                        $query = LlmRoutingPolicy::query();
                        $query->getQuery()->distinct()->orderBy('purpose');

                        return $query->pluck('purpose', 'purpose')->all();
                    }),
                SelectFilter::make('complexity_tier')
                    ->label(__('controllm::controllm.ui.complexity_tier'))
                    ->options(LlmRoutingPolicyForm::complexityTierOptions()),
                SelectFilter::make('model_id')
                    ->label(__('controllm::controllm.ui.model'))
                    ->options(static function (): array {
                        $query = LlmModel::query();
                        $query->getQuery()->orderBy('sort_order')->orderBy('model_key');

                        return $query->pluck('model_key', 'id')->all();
                    }),
                TernaryFilter::make('is_active')
                    ->label(__('controllm::controllm.ui.active')),
            ])
            ->recordActions([
                ...$extraActions,
                ViewAction::make(),
                EditAction::make(),
            ]);
    }
}
