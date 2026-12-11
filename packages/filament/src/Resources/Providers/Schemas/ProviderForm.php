<?php

declare(strict_types=1);

namespace ControLlm\Filament\Resources\Providers\Schemas;

use Closure;
use ControLlm\Infrastructure\Eloquent\Provider;
use ControLlm\Infrastructure\Transport\ProviderEndpointPolicy;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use InvalidArgumentException;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final class ProviderForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Provider Connection')
                    ->schema([
                        TextInput::make('code')
                            ->label('Provider code')
                            ->required()
                            ->maxLength(64)
                            ->regex('/^[a-z0-9][a-z0-9_-]{0,63}$/')
                            ->unique(table: Provider::class, column: 'code', ignoreRecord: true)
                            ->columnSpanFull(),
                        TextInput::make('driver')
                            ->label('Driver')
                            ->required()
                            ->maxLength(64)
                            ->columnSpanFull(),
                        Select::make('transport_kind')
                            ->label('Transport kind')
                            ->options([
                                'direct_api' => 'direct_api',
                                'agenthub_gateway' => 'agenthub_gateway',
                            ])
                            ->default('direct_api')
                            ->required()
                            ->columnSpanFull(),
                        TextInput::make('base_url')
                            ->label('API Base URL')
                            ->url()
                            ->maxLength(2048)
                            ->rules([
                                static function (): Closure {
                                    return static function (string $attribute, mixed $value, Closure $fail): void {
                                        if (blank($value)) {
                                            return;
                                        }

                                        if (! is_string($value)) {
                                            $fail('API Base URL must be a string.');

                                            return;
                                        }

                                        try {
                                            app(ProviderEndpointPolicy::class)->assertAllowed($value);
                                        } catch (InvalidArgumentException $exception) {
                                            $fail($exception->getMessage());
                                        }
                                    };
                                },
                            ])
                            ->columnSpanFull(),
                    ]),
                Section::make('Parameters & Availability')
                    ->schema([
                        KeyValue::make('connection_config')
                            ->label('Connection config')
                            ->columnSpanFull(),
                        Toggle::make('is_active')
                            ->label('Active')
                            ->default(true)
                            ->required(),
                    ])
                    ->columns(2),
            ]);
    }
}
