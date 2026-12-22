<?php

declare(strict_types=1);

namespace ControLlm\Filament\Resources\LlmModels\Schemas;

use Closure;
use ControLlm\Domain\Dto\Requests\PricingSnapshot;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Filament\Internal\OptionLabels;
use ControLlm\Infrastructure\Eloquent\LlmModel;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Packman\Attributes\Api;
use Throwable;

#[Api(since: '1.0')]
final class LlmModelForm
{
    public const array VENDORS = [
        'openai' => 'OpenAI',
        'gemini' => 'Google Gemini',
        'openai_compatible' => 'OpenAI-compatible gateway',
    ];

    public const array COMPLEXITY_TIERS = [
        'triage' => 'Triage',
        'low' => 'Low',
        'medium' => 'Medium',
        'high' => 'High',
    ];

    public const array EFFORTS = [
        'none' => 'None',
        'minimal' => 'Minimal',
        'low' => 'Low',
        'medium' => 'Medium',
        'high' => 'High',
        'xhigh' => 'Extra high',
        'max' => 'Max',
    ];

    public const array WIRE_PROTOCOLS = [
        'responses' => 'OpenAI Responses API (/v1/responses)',
        'generate_content' => 'Gemini GenerateContent (GA v1)',
        'interactions' => 'Gemini Interactions API',
        'chat_completions' => 'OpenAI-compatible Chat Completions',
    ];

    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('controllm::controllm.ui.model_identity_limits'))
                    ->schema([
                        TextInput::make('model_key')
                            ->label(__('controllm::controllm.ui.model_key'))
                            ->required()
                            ->maxLength(128)
                            ->regex('/^[a-zA-Z0-9][a-zA-Z0-9._-]{0,127}$/D')
                            ->unique(ignoreRecord: true)
                            ->rules([
                                static fn (): Closure => static function (string $attribute, mixed $value, Closure $fail): void {
                                    if (! is_string($value) || trim($value) === '') {
                                        return;
                                    }

                                    if (LlmModel::isBannedModelKey(trim($value))) {
                                        $fail(__('controllm::controllm.ui.blocked_model', ['model' => $value]));
                                    }
                                },
                            ]),
                        TextInput::make('display_name')
                            ->label(__('controllm::controllm.ui.display_name'))
                            ->required()
                            ->maxLength(128),
                        Select::make('vendor')
                            ->label(__('controllm::controllm.ui.vendor'))
                            ->options(OptionLabels::translate(self::VENDORS))
                            ->required(),
                        Select::make('complexity_tier')
                            ->label(__('controllm::controllm.ui.complexity_tier'))
                            ->options(OptionLabels::translate(self::COMPLEXITY_TIERS))
                            ->required(),
                        TextInput::make('context_window_tokens')
                            ->label(__('controllm::controllm.ui.context_window_tokens'))
                            ->numeric()
                            ->integer()
                            ->minValue(1024)
                            ->required(),
                        TextInput::make('long_context_threshold_tokens')
                            ->label(__('controllm::controllm.ui.long_context_threshold_tokens'))
                            ->numeric()
                            ->integer()
                            ->minValue(1024)
                            ->nullable(),
                        TextInput::make('max_output_tokens')
                            ->label(__('controllm::controllm.ui.max_output_tokens'))
                            ->numeric()
                            ->integer()
                            ->minValue(256)
                            ->required(),
                        Select::make('allowed_efforts')
                            ->label(__('controllm::controllm.ui.allowed_reasoning_efforts'))
                            ->multiple()
                            ->options(OptionLabels::translate(self::EFFORTS))
                            ->required(),
                        Select::make('default_effort')
                            ->label(__('controllm::controllm.ui.default_effort'))
                            ->options(OptionLabels::translate(self::EFFORTS))
                            ->nullable()
                            ->rules([
                                static fn (Get $get): Closure => static function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                                    if ($value === null || $value === '') {
                                        return;
                                    }
                                    $allowed = $get('allowed_efforts');
                                    if (! is_array($allowed) || ! in_array($value, $allowed, true)) {
                                        $fail(__('controllm::controllm.ui.invalid_default_effort'));
                                    }
                                },
                            ]),
                        TextInput::make('sort_order')
                            ->label(__('controllm::controllm.ui.sort_order'))
                            ->numeric()
                            ->integer()
                            ->default(100)
                            ->required(),
                        Toggle::make('is_active')
                            ->label(__('controllm::controllm.ui.active'))
                            ->default(true)
                            ->required(),
                    ])
                    ->columns(2),

                Section::make(__('controllm::controllm.ui.lifecycle_eol'))
                    ->schema([
                        DatePicker::make('knowledge_cutoff_date')
                            ->label(__('controllm::controllm.ui.knowledge_cutoff'))
                            ->nullable(),
                        DatePicker::make('eol_date')
                            ->label(__('controllm::controllm.ui.eol_date'))
                            ->nullable(),
                        TextInput::make('successor_model_key')
                            ->label(__('controllm::controllm.ui.successor_model_key'))
                            ->maxLength(128)
                            ->nullable(),
                    ])
                    ->columns(3),

                Section::make(__('controllm::controllm.ui.pricing_microusd_per_1m_tokens'))
                    ->schema([
                        TextInput::make('pricing.schema_version')
                            ->label(__('controllm::controllm.ui.pricing_schema_version'))
                            ->numeric()
                            ->integer()
                            ->in([2])
                            ->default(2)
                            ->required()
                            ->rules([
                                static fn (Get $get, ?LlmModel $record): Closure => static function (string $attribute, mixed $value, Closure $fail) use ($get, $record): void {
                                    $pricing = $get('pricing');
                                    $payload = [
                                        'context_window_tokens' => $get('context_window_tokens'),
                                        'max_output_tokens' => $get('max_output_tokens'),
                                        'long_context_threshold_tokens' => $get('long_context_threshold_tokens'),
                                        'pricing' => is_array($pricing) ? $pricing : [],
                                    ];
                                    if ($record !== null) {
                                        $payload['pricing'] = array_replace($record->pricing, $payload['pricing']);
                                    }
                                    $error = self::pricingValidationError($payload, $record);
                                    if ($error !== null) {
                                        $fail($error);
                                    }
                                },
                            ]),
                        TextInput::make('pricing.currency')
                            ->label(__('controllm::controllm.ui.currency'))
                            ->default('USD')
                            ->maxLength(3)
                            ->regex('/^[A-Z]{3}$/D')
                            ->required(),
                        TextInput::make('pricing.input_per_1m')
                            ->label(__('controllm::controllm.ui.input_microusd_1m'))
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->maxValue(1_000_000_000_000)
                            ->required(),
                        TextInput::make('pricing.cached_input_per_1m')
                            ->label(__('controllm::controllm.ui.cached_input_microusd_1m'))
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->maxValue(1_000_000_000_000)
                            ->default(0)
                            ->required(),
                        TextInput::make('pricing.cache_write_30m_per_1m')
                            ->label(__('controllm::controllm.ui.cache_write_30m_microusd_1m'))
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->maxValue(1_000_000_000_000)
                            ->default(0),
                        TextInput::make('pricing.cache_write_12h_per_1m')
                            ->label(__('controllm::controllm.ui.cache_write_12h_microusd_1m'))
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->maxValue(1_000_000_000_000)
                            ->default(0),
                        TextInput::make('pricing.output_per_1m')
                            ->label(__('controllm::controllm.ui.output_microusd_1m'))
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->maxValue(1_000_000_000_000)
                            ->required(),
                        TextInput::make('pricing.thinking_per_1m')
                            ->label(__('controllm::controllm.ui.thinking_microusd_1m'))
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->maxValue(1_000_000_000_000)
                            ->default(0)
                            ->required(),
                        Toggle::make('pricing.thinking_included_in_output')
                            ->label(__('controllm::controllm.ui.thinking_included_in_output_tokens'))
                            ->default(true),
                        TextInput::make('pricing.long_context_input_multiplier')
                            ->label(__('controllm::controllm.ui.long_context_multiplier_input'))
                            ->default('1.0')
                            ->rules([self::positiveMultiplierRule()])
                            ->required(),
                        TextInput::make('pricing.long_context_output_multiplier')
                            ->label(__('controllm::controllm.ui.long_context_multiplier_output'))
                            ->default('1.0')
                            ->rules([self::positiveMultiplierRule()])
                            ->required(),
                        TextInput::make('pricing.batch_multiplier')
                            ->label(__('controllm::controllm.ui.batch_multiplier'))
                            ->default('0.5')
                            ->nullable()
                            ->rules([self::positiveMultiplierRule()]),
                        TextInput::make('pricing.flex_multiplier')
                            ->label(__('controllm::controllm.ui.flex_multiplier'))
                            ->nullable()
                            ->rules([self::positiveMultiplierRule()]),
                        TextInput::make('pricing.bg_2h_multiplier')
                            ->label(__('controllm::controllm.ui.bg_2h_multiplier'))
                            ->nullable()
                            ->rules([self::positiveMultiplierRule()]),
                        TextInput::make('pricing.bg_8h_multiplier')
                            ->label(__('controllm::controllm.ui.bg_8h_multiplier'))
                            ->nullable()
                            ->rules([self::positiveMultiplierRule()]),
                        TextInput::make('pricing.priority_multiplier')
                            ->label(__('controllm::controllm.ui.priority_multiplier'))
                            ->nullable()
                            ->rules([self::positiveMultiplierRule()]),
                        TextInput::make('pricing.cache_storage_per_1m_hour')
                            ->label(__('controllm::controllm.ui.cache_storage_microusd_1m_hour'))
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->maxValue(1_000_000_000_000)
                            ->default(0),
                    ])
                    ->columns(3),

                Section::make(__('controllm::controllm.ui.capabilities'))
                    ->schema([
                        Select::make('capabilities.wire_protocol')
                            ->label(__('controllm::controllm.ui.wire_protocol'))
                            ->options(OptionLabels::translate(self::WIRE_PROTOCOLS))
                            ->default('responses')
                            ->required(),
                        Toggle::make('capabilities.native_json_schema')
                            ->label(__('controllm::controllm.ui.native_json_schema'))
                            ->default(true),
                        Toggle::make('capabilities.strict_json_schema')
                            ->label(__('controllm::controllm.ui.strict_json_schema'))
                            ->default(true),
                        Toggle::make('capabilities.raw_pdf_vision')
                            ->label(__('controllm::controllm.ui.native_pdf_vision'))
                            ->default(true),
                        Toggle::make('capabilities.files_api')
                            ->label(__('controllm::controllm.ui.files_api'))
                            ->default(true),
                        Toggle::make('capabilities.native_excel_input')
                            ->label(__('controllm::controllm.ui.native_excel_input'))
                            ->default(false),
                        Toggle::make('capabilities.explicit_context_cache')
                            ->label(__('controllm::controllm.ui.explicit_context_cache'))
                            ->default(false),
                        Toggle::make('capabilities.implicit_context_cache')
                            ->label(__('controllm::controllm.ui.implicit_context_cache'))
                            ->default(false),
                        Toggle::make('capabilities.prompt_cache_breakpoints')
                            ->label(__('controllm::controllm.ui.prompt_cache_breakpoints'))
                            ->default(false),
                        Select::make('capabilities.prompt_cache_ttls')
                            ->label(__('controllm::controllm.ui.prompt_cache_ttls'))
                            ->multiple()
                            ->options([
                                '30m' => '30m',
                                '12h' => '12h',
                            ])
                            ->default([]),
                        Toggle::make('capabilities.supports_attachments')
                            ->label(__('controllm::controllm.ui.supports_attachments'))
                            ->default(true),
                        Toggle::make('capabilities.supports_batch_api')
                            ->label(__('controllm::controllm.ui.batch_api'))
                            ->default(true),
                        Toggle::make('capabilities.supports_flex_tier')
                            ->label(__('controllm::controllm.ui.flex_tier'))
                            ->default(false),
                        Toggle::make('capabilities.supports_background_mode')
                            ->label(__('controllm::controllm.ui.background_mode'))
                            ->default(false),
                        Toggle::make('capabilities.supports_interactions_page_options')
                            ->label(__('controllm::controllm.ui.interactions_page_options'))
                            ->default(false),
                    ])
                    ->columns(3),
            ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function sanitizePayload(array $data): array
    {
        $modelKey = is_string($data['model_key'] ?? null) ? trim($data['model_key']) : '';
        $capabilities = is_array($data['capabilities'] ?? null) ? $data['capabilities'] : [];
        $capabilities['allows_free_tier_commercial'] = false;
        if (str_starts_with(strtolower($modelKey), 'gemini-4-')) {
            $capabilities['explicit_context_cache'] = false;
        }
        if (array_key_exists('prompt_cache_ttls', $capabilities) && is_array($capabilities['prompt_cache_ttls'])) {
            $capabilities['prompt_cache_ttls'] = array_values(array_filter(
                $capabilities['prompt_cache_ttls'],
                static fn (mixed $ttl): bool => is_string($ttl) && $ttl !== '',
            ));
        }
        $data['capabilities'] = $capabilities;

        $pricing = is_array($data['pricing'] ?? null) ? $data['pricing'] : [];
        foreach ([
            'schema_version',
            'input_per_1m',
            'cached_input_per_1m',
            'cache_write_30m_per_1m',
            'cache_write_12h_per_1m',
            'output_per_1m',
            'thinking_per_1m',
            'cache_storage_per_1m_hour',
        ] as $intKey) {
            if (array_key_exists($intKey, $pricing) && is_numeric($pricing[$intKey])) {
                $pricing[$intKey] = (int) $pricing[$intKey];
            }
        }
        $data['pricing'] = $pricing;

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function pricingValidationError(array $data, ?LlmModel $existing = null): ?string
    {
        $sanitized = self::sanitizePayload($data);
        $pricing = is_array($sanitized['pricing'] ?? null) ? $sanitized['pricing'] : [];
        if (! array_key_exists('input_per_1m', $pricing) || ! is_numeric($pricing['input_per_1m'])
            || ! array_key_exists('output_per_1m', $pricing) || ! is_numeric($pricing['output_per_1m'])) {
            return null;
        }

        $schemaVersion = is_numeric($pricing['schema_version'] ?? null) ? (int) $pricing['schema_version'] : 2;
        $currency = is_string($pricing['currency'] ?? null) ? trim($pricing['currency']) : 'USD';
        $rawInputMax = $sanitized['context_window_tokens'] ?? $existing?->context_window_tokens;
        $inputMaxTokens = is_numeric($rawInputMax) ? max(1, (int) $rawInputMax) : 1;
        $rawOutputMax = $sanitized['max_output_tokens'] ?? $existing?->max_output_tokens;
        $outputMaxTokens = is_numeric($rawOutputMax) ? max(1, (int) $rawOutputMax) : 1;
        $longThresholdRaw = $sanitized['long_context_threshold_tokens'] ?? $existing?->long_context_threshold_tokens;
        $longThreshold = is_numeric($longThresholdRaw) ? (int) $longThresholdRaw : null;

        $thinkingIncluded = (bool) ($pricing['thinking_included_in_output'] ?? true);
        $thinkingMaxTokens = $thinkingIncluded ? 0 : $outputMaxTokens;

        $write30m = isset($pricing['cache_write_30m_per_1m']) && is_numeric($pricing['cache_write_30m_per_1m'])
            ? (int) $pricing['cache_write_30m_per_1m']
            : null;
        $write12h = isset($pricing['cache_write_12h_per_1m']) && is_numeric($pricing['cache_write_12h_per_1m'])
            ? (int) $pricing['cache_write_12h_per_1m']
            : null;

        $longInMult = isset($pricing['long_context_input_multiplier']) && is_scalar($pricing['long_context_input_multiplier'])
            && trim((string) $pricing['long_context_input_multiplier']) !== ''
            ? trim((string) $pricing['long_context_input_multiplier'])
            : null;
        $longOutMult = isset($pricing['long_context_output_multiplier']) && is_scalar($pricing['long_context_output_multiplier'])
            && trim((string) $pricing['long_context_output_multiplier']) !== ''
            ? trim((string) $pricing['long_context_output_multiplier'])
            : null;

        $tierMultipliers = ['1.0'];
        foreach (['batch_multiplier', 'flex_multiplier', 'bg_2h_multiplier', 'bg_8h_multiplier', 'priority_multiplier'] as $tierKey) {
            $raw = $pricing[$tierKey] ?? null;
            if (is_scalar($raw) && trim((string) $raw) !== '') {
                $tierMultipliers[] = trim((string) $raw);
            }
        }
        $plannedTtls = ['none'];
        if ($write30m !== null && $write30m > 0) {
            $plannedTtls[] = '30m';
        }
        if ($write12h !== null && $write12h > 0) {
            $plannedTtls[] = '12h';
        }

        try {
            foreach ($tierMultipliers as $tierMult) {
                foreach ($plannedTtls as $ttl) {
                    new PricingSnapshot(
                        currency: $currency,
                        version: 'catalog/2',
                        purpose: OperationPurpose::Generate,
                        inputMaxTokens: $inputMaxTokens,
                        outputMaxTokens: $outputMaxTokens,
                        thinkingMaxTokens: $thinkingMaxTokens,
                        thinkingIncludedInOutput: $thinkingIncluded,
                        inputPerMillion: (int) $pricing['input_per_1m'],
                        outputPerMillion: (int) $pricing['output_per_1m'],
                        thinkingPerMillion: is_numeric($pricing['thinking_per_1m'] ?? null) ? (int) $pricing['thinking_per_1m'] : 0,
                        fixedCharge: 0,
                        cacheCreateCharge: 0,
                        storageTokenHoursMax: 0,
                        storagePerTokenHour: 0,
                        boundEvidence: 'catalog:form-validation',
                        validUntil: '2099-01-01T00:00:00Z',
                        cachedInputPerMillion: is_numeric($pricing['cached_input_per_1m'] ?? null) ? (int) $pricing['cached_input_per_1m'] : 0,
                        schemaVersion: $schemaVersion,
                        cacheWrite30mPerMillion: $write30m,
                        cacheWrite12hPerMillion: $write12h,
                        longContextThresholdTokens: $longThreshold,
                        longContextInputMultiplier: $longInMult,
                        longContextOutputMultiplier: $longOutMult,
                        serviceTier: 'standard',
                        tierMultiplier: $tierMult,
                        regionalMultiplier: '1.0',
                        plannedCacheTtl: $ttl,
                    );
                }
            }
        } catch (Throwable) {
            return __('controllm::controllm.ui.bad_pricing');
        }

        return null;
    }

    /** @return Closure(): (Closure(string, mixed, Closure(string): void): void) */
    private static function positiveMultiplierRule(): Closure
    {
        return static fn (): Closure => static function (string $attribute, mixed $value, Closure $fail): void {
            if ($value === null || $value === '') {
                return;
            }
            $str = is_scalar($value) ? trim((string) $value) : '';
            if ($str === ''
                || preg_match('/^(?:0|[1-9]\d{0,5})(?:\.\d{1,6})?$/D', $str) !== 1
                || ! is_numeric($str)
                || bccomp($str, '0', 6) <= 0
                || bccomp($str, '100', 6) > 0) {
                $fail(__('controllm::controllm.ui.invalid_multiplier'));
            }
        };
    }
}
