<?php

declare(strict_types=1);

namespace ControLlm\Filament\Resources\LlmRoutingPolicies\Tables;

use ControLlm\Domain\Enums\ComplexityTier;
use ControLlm\Filament\ControLlmPlugin;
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
                    ->label('Scope')
                    ->badge()
                    ->sortable(),
                TextColumn::make('purpose')
                    ->label('Purpose')
                    ->badge()
                    ->sortable(),
                TextColumn::make('complexity_tier')
                    ->label('Complexity tier')
                    ->formatStateUsing(static fn (?string $state): string => $state === null ? '—' : (ComplexityTier::tryFrom($state)?->label() ?? $state))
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
                    ->label('Priority')
                    ->numeric()
                    ->sortable(),
                TextColumn::make('model.model_key')
                    ->label('Model')
                    ->searchable()
                    ->description(static fn (LlmRoutingPolicy $record): string => $record->model->display_name),
                TextColumn::make('preferred_execution_via')
                    ->label('Channel')
                    ->formatStateUsing(static fn (?string $state): string => $state === null ? 'Any' : (LlmRoutingPolicyForm::EXECUTION_VIA[$state] ?? $state))
                    ->badge()
                    ->visibleFrom('md'),
                TextColumn::make('input_mode')
                    ->label('Input mode')
                    ->formatStateUsing(static fn (?string $state): string => $state === null ? '—' : (LlmRoutingPolicyForm::INPUT_MODES[$state] ?? $state))
                    ->visibleFrom('lg'),
                TextColumn::make('effort')
                    ->label('Effort')
                    ->formatStateUsing(static fn (string $state): string => LlmModelForm::EFFORTS[$state] ?? $state)
                    ->placeholder('Default')
                    ->badge()
                    ->visibleFrom('md'),
                TextColumn::make('pages_range')
                    ->label('Pages')
                    ->state(static function (LlmRoutingPolicy $record): string {
                        $min = $record->minPages();
                        $max = $record->maxPages();
                        if ($min === null && $max === null) {
                            return 'Any';
                        }

                        return sprintf('%s–%s', $min ?? 1, $max ?? '∞');
                    })
                    ->visibleFrom('lg'),
                TextColumn::make('max_cost_usd_micros')
                    ->label('Cost limit ($)')
                    ->formatStateUsing(static fn (mixed $state): string => is_numeric($state)
                        ? '$'.bcdiv((string) $state, '1000000', 2)
                        : '—')
                    ->visibleFrom('xl'),
                TextColumn::make('pinnedAccount.label')
                    ->label('Account')
                    ->placeholder('Auto')
                    ->toggleable(isToggledHiddenByDefault: true),
                IconColumn::make('criteria.requires_raw_pdf_vision')
                    ->label('PDF Vision')
                    ->boolean()
                    ->toggleable(isToggledHiddenByDefault: true),
                IconColumn::make('is_active')
                    ->label('Active')
                    ->boolean()
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('scope_key')
                    ->label('Scope')
                    ->options(static function (): array {
                        $query = LlmRoutingPolicy::query();
                        $query->getQuery()->distinct()->orderBy('scope_key');

                        return $query->pluck('scope_key', 'scope_key')->all();
                    }),
                SelectFilter::make('purpose')
                    ->label('Purpose')
                    ->options(static function (): array {
                        $query = LlmRoutingPolicy::query();
                        $query->getQuery()->distinct()->orderBy('purpose');

                        return $query->pluck('purpose', 'purpose')->all();
                    }),
                SelectFilter::make('complexity_tier')
                    ->label('Complexity tier')
                    ->options(LlmRoutingPolicyForm::complexityTierOptions()),
                SelectFilter::make('model_id')
                    ->label('Model')
                    ->options(static function (): array {
                        $query = LlmModel::query();
                        $query->getQuery()->orderBy('sort_order')->orderBy('model_key');

                        return $query->pluck('model_key', 'id')->all();
                    }),
                TernaryFilter::make('is_active')
                    ->label('Active'),
            ])
            ->recordActions([
                ...$extraActions,
                ViewAction::make(),
                EditAction::make(),
            ]);
    }
}
