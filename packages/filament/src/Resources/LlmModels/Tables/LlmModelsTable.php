<?php

declare(strict_types=1);

namespace ControLlm\Filament\Resources\LlmModels\Tables;

use Carbon\CarbonImmutable;
use ControLlm\Domain\Enums\ComplexityTier;
use ControLlm\Filament\Resources\LlmModels\Schemas\LlmModelForm;
use ControLlm\Infrastructure\Eloquent\LlmModel;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final class LlmModelsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('sort_order')
            ->columns([
                TextColumn::make('model_key')
                    ->label('Model key')
                    ->searchable()
                    ->sortable()
                    ->copyable()
                    ->description(static fn (LlmModel $record): string => $record->display_name),
                TextColumn::make('vendor')
                    ->label('Vendor')
                    ->formatStateUsing(static fn (?string $state): string => $state === null ? '—' : (LlmModelForm::VENDORS[$state] ?? $state))
                    ->badge()
                    ->sortable(),
                TextColumn::make('complexity_tier')
                    ->label('Complexity tier')
                    ->formatStateUsing(static fn (string $state): string => ComplexityTier::tryFrom($state)?->label() ?? $state)
                    ->badge()
                    ->color(static fn (?string $state): string => match ($state) {
                        'triage' => 'gray',
                        'low' => 'info',
                        'medium' => 'warning',
                        'high' => 'danger',
                        default => 'gray',
                    })
                    ->sortable(),
                TextColumn::make('context_window_tokens')
                    ->label('Context')
                    ->numeric()
                    ->sortable()
                    ->visibleFrom('md'),
                TextColumn::make('max_output_tokens')
                    ->label('Max output')
                    ->numeric()
                    ->sortable()
                    ->visibleFrom('lg'),
                TextColumn::make('allowed_efforts')
                    ->label('Allowed efforts')
                    ->formatStateUsing(static fn (string $state): string => LlmModelForm::EFFORTS[$state] ?? $state)
                    ->badge()
                    ->visibleFrom('md'),
                TextColumn::make('pricing_summary')
                    ->label('Pricing ($/1M in · out)')
                    ->state(static fn (LlmModel $record): string => sprintf(
                        '$%s · $%s',
                        bcdiv((string) $record->inputPer1mMicros(), '1000000', 2),
                        bcdiv((string) $record->outputPer1mMicros(), '1000000', 2),
                    )),
                TextColumn::make('eol_date')
                    ->label('EOL')
                    ->date('Y-m-d')
                    ->placeholder('—')
                    ->badge()
                    ->color(static function (?CarbonImmutable $state): string {
                        if ($state === null) {
                            return 'gray';
                        }
                        if ($state->isPast() || $state->lte(CarbonImmutable::now()->addDays(14))) {
                            return 'danger';
                        }
                        if ($state->lte(CarbonImmutable::now()->addDays(30))) {
                            return 'warning';
                        }

                        return 'success';
                    })
                    ->sortable(),
                IconColumn::make('is_active')
                    ->label('Active')
                    ->boolean()
                    ->sortable(),
                TextColumn::make('sort_order')
                    ->label('Sort order')
                    ->numeric()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('vendor')
                    ->label('Vendor')
                    ->options(LlmModelForm::VENDORS),
                SelectFilter::make('complexity_tier')
                    ->label('Complexity tier')
                    ->options(LlmModelForm::COMPLEXITY_TIERS),
                TernaryFilter::make('is_active')
                    ->label('Active'),
            ])
            ->recordActions([
                EditAction::make(),
            ]);
    }
}
