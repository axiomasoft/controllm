<?php

declare(strict_types=1);

namespace ControLlm\Filament\Resources\LlmAccounts\Schemas;

use Closure;
use ControLlm\Filament\Internal\OptionLabels;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Support\Str;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final class LlmAccountForm
{
    public const array EXECUTION_VIA = [
        'direct_api' => 'Direct API',
        'remote_cli' => 'External CLI (subscription)',
        'remote_api' => 'External Gateway API',
    ];

    public const array BILLING_MODES = [
        'metered_api' => 'Metered API (metered_api)',
        'subscription_quota' => 'Subscription quota (subscription_quota)',
    ];

    public const array ALLOWED_BILLING_TIERS = LlmAccount::BILLING_TIER_LABELS;

    public const array STATUSES = [
        'active' => 'Active',
        'cooldown' => 'Cooldown (429/503)',
        'balance_exhausted' => 'Balance exhausted (402/429)',
        'quota_exhausted' => 'Quota exhausted',
        'spend_limit_exceeded' => 'Spend limit exceeded',
        'auth_expired' => 'Auth expired (401/403)',
        'disabled' => 'Disabled',
    ];

    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('controllm::controllm.ui.identity_execution_channel'))
                    ->schema([
                        Select::make('provider_id')
                            ->label(__('controllm::controllm.ui.provider'))
                            ->relationship('provider', 'code')
                            ->required(),
                        TextInput::make('label')
                            ->label(__('controllm::controllm.ui.account_label'))
                            ->required()
                            ->maxLength(128)
                            ->unique(ignoreRecord: true),
                        TextInput::make('execution_via')
                            ->label(__('controllm::controllm.ui.execution_channel'))
                            ->datalist(array_keys(self::EXECUTION_VIA))
                            ->default('direct_api')
                            ->maxLength(32)
                            ->required(),
                        TextInput::make('budget_account_id')
                            ->label(__('controllm::controllm.ui.budget_account_id'))
                            ->required()
                            ->maxLength(128),
                        TextInput::make('billing_group_id')
                            ->label(__('controllm::controllm.ui.billing_group_id'))
                            ->maxLength(128)
                            ->nullable(),
                        TextInput::make('credential_key')
                            ->label(__('controllm::controllm.ui.credential_key'))
                            ->maxLength(128)
                            ->nullable(),
                        TextInput::make('remote_connection_id')
                            ->label(__('controllm::controllm.ui.remote_connection_id'))
                            ->maxLength(128)
                            ->nullable(),
                        TextInput::make('remote_account_id')
                            ->label(__('controllm::controllm.ui.remote_account_id'))
                            ->uuid()
                            ->nullable()
                            ->rules([
                                static fn (Get $get, ?LlmAccount $record): Closure => static function (string $attribute, mixed $value, Closure $fail) use ($get, $record): void {
                                    if (! is_string($value) || trim($value) === '' || ! Str::isUuid(trim($value))) {
                                        return;
                                    }
                                    $connectionId = $get('remote_connection_id');
                                    if (! is_string($connectionId) || trim($connectionId) === '') {
                                        return;
                                    }
                                    $recordId = $record?->id;
                                    $query = LlmAccount::query()
                                        ->where('remote_connection_id', trim($connectionId))
                                        ->where('remote_account_id', trim($value));
                                    if ($recordId !== null) {
                                        $query->whereKeyNot($recordId);
                                    }
                                    $exists = $query->getQuery()->exists();
                                    if ($exists) {
                                        $fail(__('controllm::controllm.ui.duplicate_account'));
                                    }
                                },
                            ]),
                        TextInput::make('remote_provider')
                            ->label(__('controllm::controllm.ui.remote_provider'))
                            ->maxLength(64)
                            ->nullable(),
                    ])
                    ->columns(2),

                Section::make(__('controllm::controllm.ui.billing_limits_overspend_protection'))
                    ->schema([
                        Select::make('billing_mode')
                            ->label(__('controllm::controllm.ui.billing_mode'))
                            ->options(OptionLabels::translate(self::BILLING_MODES))
                            ->default('metered_api')
                            ->live()
                            ->required(),
                        Select::make('billing_tier')
                            ->label(__('controllm::controllm.ui.billing_tier'))
                            ->options(OptionLabels::translate(self::ALLOWED_BILLING_TIERS))
                            ->default('paid_standard')
                            ->required()
                            ->rules([
                                static fn (Get $get): Closure => static function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                                    if ($value === LlmAccount::BANNED_BILLING_TIER) {
                                        $fail(__('controllm::controllm.ui.free_tier_forbidden'));

                                        return;
                                    }
                                    if ($value === 'unknown_unverified' || ! is_string($value)) {
                                        return;
                                    }
                                    $mode = $get('billing_mode');
                                    if (! is_string($mode) || ! LlmAccount::isVerifiedTierForMode($mode, $value)) {
                                        $fail(__('controllm::controllm.ui.bad_tier', ['tier' => $value, 'mode' => is_string($mode) ? $mode : '']));
                                    }
                                },
                            ]),
                        Select::make('status')
                            ->label(__('controllm::controllm.ui.status'))
                            ->options(OptionLabels::translate(self::STATUSES))
                            ->default('active')
                            ->required(),
                        TextInput::make('max_concurrency')
                            ->label(__('controllm::controllm.ui.max_concurrency'))
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->maxValue(128)
                            ->default(4)
                            ->required(),
                        TextInput::make('daily_budget_micros')
                            ->label(__('controllm::controllm.ui.daily_budget_microusd'))
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->nullable()
                            ->visible(static fn (Get $get): bool => $get('billing_mode') !== 'subscription_quota')
                            ->dehydrated(static fn (Get $get): bool => $get('billing_mode') !== 'subscription_quota'),
                        TextInput::make('ten_min_spend_guard_micros')
                            ->label(__('controllm::controllm.ui.10_minute_spend_guard_microusd'))
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->nullable()
                            ->visible(static fn (Get $get): bool => $get('billing_mode') !== 'subscription_quota')
                            ->dehydrated(static fn (Get $get): bool => $get('billing_mode') !== 'subscription_quota'),
                        Toggle::make('locally_enabled')
                            ->label(__('controllm::controllm.ui.locally_enabled'))
                            ->default(true)
                            ->required(),
                        Toggle::make('is_available_remote')
                            ->label(__('controllm::controllm.ui.available_remotely'))
                            ->default(true)
                            ->required(),
                    ])
                    ->columns(2),
            ]);
    }
}
