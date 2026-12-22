<?php

declare(strict_types=1);

namespace ControLlm\Filament\Resources\Providers\Tables;

use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final class ProvidersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('code')
                    ->label(__('controllm::controllm.ui.code'))
                    ->searchable()
                    ->copyable(),
                TextColumn::make('driver')
                    ->label(__('controllm::controllm.ui.driver'))
                    ->searchable(),
                TextColumn::make('base_url')
                    ->label(__('controllm::controllm.ui.base_url'))
                    ->wrap()
                    ->toggleable(),
                IconColumn::make('is_active')
                    ->label(__('controllm::controllm.ui.active'))
                    ->boolean(),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                TernaryFilter::make('is_active')->label(__('controllm::controllm.ui.active')),
            ])
            ->recordActions([
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }
}
