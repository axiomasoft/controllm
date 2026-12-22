<?php

declare(strict_types=1);

namespace ControLlm\Filament\Resources\Providers\Schemas;

use Closure;
use ControLlm\Infrastructure\Eloquent\Provider;
use ControLlm\Infrastructure\Transport\ProviderEndpointPolicy;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use InvalidArgumentException;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final class ProviderForm
{
    /** @var list<string> */
    public const array SYSTEM_CONFIG_KEYS = [
        'remote_catalog',
        'agenthub_catalog',
        'webhook_endpoints',
    ];

    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('controllm::controllm.ui.provider_connection'))
                    ->schema([
                        TextInput::make('code')
                            ->label(__('controllm::controllm.ui.provider_code'))
                            ->required()
                            ->maxLength(64)
                            ->regex('/^[a-z0-9][a-z0-9_-]{0,63}$/')
                            ->unique(table: Provider::class, column: 'code', ignoreRecord: true)
                            ->columnSpanFull(),
                        TextInput::make('driver')
                            ->label(__('controllm::controllm.ui.driver'))
                            ->required()
                            ->maxLength(64)
                            ->columnSpanFull(),
                        TextInput::make('transport_kind')
                            ->label(__('controllm::controllm.ui.transport_kind'))
                            ->datalist(['direct_api', 'async_gateway'])
                            ->default('direct_api')
                            ->maxLength(32)
                            ->required()
                            ->columnSpanFull(),
                        TextInput::make('base_url')
                            ->label(__('controllm::controllm.ui.api_base_url'))
                            ->url()
                            ->maxLength(2048)
                            ->rules([
                                static function (): Closure {
                                    return static function (string $attribute, mixed $value, Closure $fail): void {
                                        if (blank($value)) {
                                            return;
                                        }

                                        if (! is_string($value)) {
                                            $fail(__('controllm::controllm.ui.url_string'));

                                            return;
                                        }

                                        try {
                                            app(ProviderEndpointPolicy::class)->assertAllowed($value);
                                        } catch (InvalidArgumentException) {
                                            $fail(__('controllm::controllm.ui.bad_url'));
                                        }
                                    };
                                },
                            ])
                            ->columnSpanFull(),
                    ]),
                Section::make(__('controllm::controllm.ui.parameters_availability'))
                    ->schema([
                        KeyValue::make('connection_config')
                            ->label(__('controllm::controllm.ui.connection_config'))
                            ->formatStateUsing(static fn (mixed $state): array => is_array($state) ? self::editableConnectionConfig($state) : [])
                            ->columnSpanFull(),
                        Toggle::make('is_active')
                            ->label(__('controllm::controllm.ui.active'))
                            ->default(true)
                            ->required(),
                    ])
                    ->columns(2),
            ]);
    }

    /**
     * Filters out nested or system-managed connection_config keys before rendering in KeyValue.
     *
     * @param  array<array-key, mixed>  $config
     * @return array<string, bool|float|int|string|null>
     */
    public static function editableConnectionConfig(array $config): array
    {
        $editable = [];
        foreach ($config as $key => $value) {
            if (! is_string($key) || in_array($key, self::SYSTEM_CONFIG_KEYS, true)) {
                continue;
            }
            if ($value !== null && ! is_scalar($value)) {
                continue;
            }
            $editable[$key] = $value;
        }

        return $editable;
    }

    /**
     * Preserves nested and system-managed connection_config keys across KeyValue form saves.
     *
     * @param  array<array-key, mixed>  $existing
     * @param  array<array-key, mixed>  $submitted
     * @return array<string, mixed>
     */
    public static function mergeConnectionConfig(array $existing, array $submitted): array
    {
        $preserved = [];
        foreach ($existing as $key => $value) {
            if (! is_string($key)) {
                continue;
            }
            if (in_array($key, self::SYSTEM_CONFIG_KEYS, true) || ($value !== null && ! is_scalar($value))) {
                $preserved[$key] = $value;
            }
        }

        $merged = [];
        foreach ($submitted as $key => $value) {
            if (! is_string($key) || array_key_exists($key, $preserved) || in_array($key, self::SYSTEM_CONFIG_KEYS, true)) {
                continue;
            }
            $merged[$key] = $value;
        }

        return [...$merged, ...$preserved];
    }
}
