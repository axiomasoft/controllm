<?php

declare(strict_types=1);

namespace ControLlm\Filament\Resources\Prompts\Schemas;

use ControLlm\Contracts\Prompts\PromptScopeRegistry;
use ControLlm\Filament\ControLlmPlugin;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final class PromptForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('controllm::controllm.ui.prompt_status'))
                    ->schema([
                        Placeholder::make('is_protected_hint')
                            ->label('')
                            ->content(__('controllm::controllm.ui.canonical_help'))
                            ->columnSpanFull(),
                    ]),
                Section::make(__('controllm::controllm.ui.scope_step'))
                    ->schema([
                        Select::make('scope_key')
                            ->label(__('controllm::controllm.ui.scope'))
                            ->options(static fn (): array => ControLlmPlugin::get()->getPromptScopePresentation()->scopeOptions())
                            ->live()
                            ->required(),
                        Textarea::make('key')
                            ->label(__('controllm::controllm.ui.prompt_key'))
                            ->required()
                            ->columnSpanFull(),
                        Select::make('step')
                            ->label(__('controllm::controllm.ui.step'))
                            ->options(static function (Get $get): array {
                                $value = $get('scope_key');
                                $scopeKey = is_string($value) && $value !== '' ? $value : 'any';
                                $scope = app(PromptScopeRegistry::class)->documentType($scopeKey);

                                return ControLlmPlugin::get()->getPromptScopePresentation()->stepOptionsFor($scope);
                            })
                            ->required()
                            ->columnSpanFull(),
                    ])
                    ->columns(2),
                Section::make(__('controllm::controllm.ui.prompt_content'))
                    ->schema([
                        Textarea::make('content')
                            ->label(__('controllm::controllm.ui.content'))
                            ->required()
                            ->columnSpanFull(),
                    ]),
                Section::make(__('controllm::controllm.ui.version_activation'))
                    ->schema([
                        TextInput::make('version')
                            ->label(__('controllm::controllm.ui.version'))
                            ->required()
                            ->numeric(),
                        TextInput::make('priority')
                            ->label(__('controllm::controllm.ui.priority'))
                            ->required()
                            ->numeric()
                            ->default(0),
                        Toggle::make('is_active')
                            ->label(__('controllm::controllm.ui.active'))
                            ->required(),
                    ])
                    ->columns(3),
            ]);
    }
}
