<?php

declare(strict_types=1);

namespace ControLlm\Filament\Resources\Prompts\Schemas;

use ControLlm\Filament\Resources\Prompts\PromptResource;
use ControLlm\Infrastructure\Eloquent\Prompt;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final class PromptInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Prompt Settings')
                    ->schema([
                        TextEntry::make('scope_key')->label('Scope'),
                        TextEntry::make('key')->label('Key'),
                        TextEntry::make('step')->label('Step'),
                        TextEntry::make('version')->label('Version'),
                        TextEntry::make('priority')->label('Priority'),
                        TextEntry::make('is_active')->label('Active')->badge(),
                        TextEntry::make('is_protected')->label('Canonical')->badge(),
                    ])
                    ->columns(3),
                Section::make('Prompt Content')
                    ->schema([
                        TextEntry::make('content')
                            ->label('Content')
                            ->extraAttributes(['class' => 'whitespace-pre-wrap font-mono'])
                            ->columnSpanFull(),
                    ]),
                Section::make('Version History')
                    ->collapsible()
                    ->collapsed()
                    ->schema([
                        RepeatableEntry::make('versions')
                            ->hiddenLabel()
                            ->state(static function (Prompt $record) {
                                $query = Prompt::query()
                                    ->where('scope_key', $record->scope_key)
                                    ->where('key', $record->key);
                                $query->getQuery()->orderByDesc('version')->limit(100);

                                return $query->get();
                            })
                            ->schema([
                                TextEntry::make('version')
                                    ->label('Version')
                                    ->url(static fn (Prompt $record): string => PromptResource::getUrl('view', ['record' => $record])),
                                TextEntry::make('step')->label('Step'),
                                TextEntry::make('priority')->label('Priority'),
                                TextEntry::make('is_active')->label('Active')->badge(),
                                TextEntry::make('is_protected')->label('Canonical')->badge(),
                            ])
                            ->columns(5),
                    ]),
            ]);
    }
}
