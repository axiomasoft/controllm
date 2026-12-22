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
                Section::make(__('controllm::controllm.ui.prompt_settings'))
                    ->schema([
                        TextEntry::make('scope_key')->label(__('controllm::controllm.ui.scope')),
                        TextEntry::make('key')->label(__('controllm::controllm.ui.key')),
                        TextEntry::make('step')->label(__('controllm::controllm.ui.step')),
                        TextEntry::make('version')->label(__('controllm::controllm.ui.version')),
                        TextEntry::make('priority')->label(__('controllm::controllm.ui.priority')),
                        TextEntry::make('is_active')->label(__('controllm::controllm.ui.active'))->badge(),
                        TextEntry::make('is_protected')->label(__('controllm::controllm.ui.canonical'))->badge(),
                    ])
                    ->columns(3),
                Section::make(__('controllm::controllm.ui.prompt_content'))
                    ->schema([
                        TextEntry::make('content')
                            ->label(__('controllm::controllm.ui.content'))
                            ->extraAttributes(['class' => 'whitespace-pre-wrap font-mono'])
                            ->columnSpanFull(),
                    ]),
                Section::make(__('controllm::controllm.ui.version_history'))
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
                                    ->label(__('controllm::controllm.ui.version'))
                                    ->url(static fn (Prompt $record): string => PromptResource::getUrl('view', ['record' => $record])),
                                TextEntry::make('step')->label(__('controllm::controllm.ui.step')),
                                TextEntry::make('priority')->label(__('controllm::controllm.ui.priority')),
                                TextEntry::make('is_active')->label(__('controllm::controllm.ui.active'))->badge(),
                                TextEntry::make('is_protected')->label(__('controllm::controllm.ui.canonical'))->badge(),
                            ])
                            ->columns(5),
                    ]),
            ]);
    }
}
