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
                Section::make('Prompt Status')
                    ->schema([
                        Placeholder::make('is_protected_hint')
                            ->label('')
                            ->content('Canonical prompts (is_protected) are managed via seeders. Panel entries are operator supplements.')
                            ->columnSpanFull(),
                    ]),
                Section::make('Scope & Step')
                    ->schema([
                        Select::make('scope_key')
                            ->label('Scope')
                            ->options(static fn (): array => ControLlmPlugin::get()->getPromptScopePresentation()->scopeOptions())
                            ->live()
                            ->required(),
                        Textarea::make('key')
                            ->label('Prompt key')
                            ->required()
                            ->columnSpanFull(),
                        Select::make('step')
                            ->label('Step')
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
                Section::make('Prompt Content')
                    ->schema([
                        Textarea::make('content')
                            ->label('Content')
                            ->required()
                            ->columnSpanFull(),
                    ]),
                Section::make('Version & Activation')
                    ->schema([
                        TextInput::make('version')
                            ->label('Version')
                            ->required()
                            ->numeric(),
                        TextInput::make('priority')
                            ->label('Priority')
                            ->required()
                            ->numeric()
                            ->default(0),
                        Toggle::make('is_active')
                            ->label('Active')
                            ->required(),
                    ])
                    ->columns(3),
            ]);
    }
}
