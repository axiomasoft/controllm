<?php

declare(strict_types=1);

namespace ControLlm\Filament\Resources\Prompts\Tables;

use ControLlm\Filament\ControLlmPlugin;
use ControLlm\Filament\Resources\Prompts\PromptResource;
use ControLlm\Infrastructure\Eloquent\Prompt;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final class PromptsTable
{
    public static function configure(Table $table): Table
    {
        $extraActions = ControLlmPlugin::get()->getActionExtension()?->recordActionsFor(PromptResource::class) ?? [];

        return $table
            ->columns([
                TextColumn::make('scope_key')
                    ->label('Scope')
                    ->sortable()
                    ->wrapHeader(),
                TextColumn::make('key')
                    ->label('Key')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('step')
                    ->label('Step')
                    ->searchable()
                    ->sortable()
                    ->visibleFrom('md'),
                TextColumn::make('version')
                    ->label('Version')
                    ->numeric()
                    ->sortable(),
                TextColumn::make('priority')
                    ->label('Priority')
                    ->numeric()
                    ->sortable()
                    ->visibleFrom('md'),
                IconColumn::make('is_active')
                    ->label('Active')
                    ->boolean(),
                IconColumn::make('is_protected')
                    ->label('Protected')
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
                SelectFilter::make('scope_key')
                    ->label('Scope')
                    ->options(static function (): array {
                        $query = Prompt::query();
                        $query->getQuery()->distinct()->orderBy('scope_key');

                        return $query->pluck('scope_key', 'scope_key')->all();
                    })
                    ->searchable(),
                SelectFilter::make('key')
                    ->label('Key')
                    ->options(static function (): array {
                        $query = Prompt::query();
                        $query->getQuery()->distinct()->orderBy('key');

                        return $query->pluck('key', 'key')->all();
                    })
                    ->searchable(),
                SelectFilter::make('step')
                    ->label('Step')
                    ->options(static function (): array {
                        $query = Prompt::query();
                        $query->getQuery()->distinct()->orderBy('step');

                        return $query->pluck('step', 'step')->all();
                    })
                    ->searchable(),
                TernaryFilter::make('is_active')
                    ->label('Active'),
                TernaryFilter::make('is_protected')
                    ->label('Protected'),
            ])
            ->recordActions([
                ...$extraActions,
                ViewAction::make(),
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->authorizeIndividualRecords('delete'),
                ]),
            ]);
    }
}
