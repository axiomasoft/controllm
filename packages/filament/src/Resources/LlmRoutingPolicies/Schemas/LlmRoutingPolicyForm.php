<?php

declare(strict_types=1);

namespace ControLlm\Filament\Resources\LlmRoutingPolicies\Schemas;

use Closure;
use ControLlm\Database\SchemaTables;
use ControLlm\Domain\Enums\ComplexityTier;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Filament\ControLlmPlugin;
use ControLlm\Filament\Internal\OptionLabels;
use ControLlm\Filament\Resources\LlmModels\Schemas\LlmModelForm;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use ControLlm\Infrastructure\Eloquent\LlmModel;
use ControLlm\Infrastructure\Eloquent\LlmRoutingPolicy;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Validation\Rule;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final class LlmRoutingPolicyForm
{
    public const array EXECUTION_VIA = [
        'direct_api' => 'Direct API',
        'remote_cli' => 'External CLI (subscription)',
        'remote_api' => 'External Gateway API',
    ];

    public const array INPUT_MODES = [
        'windowed_structured' => 'Windowed structured',
        'attached_document_dialogue' => 'Attached document (async)',
        'whole_pdf_interactions' => 'Whole PDF (Interactions / Files)',
        'hybrid_mapper' => 'Hybrid mapper',
    ];

    public const array SERVICE_TIERS = [
        'standard' => 'Standard (1.0x)',
        'bg_2h' => 'Background 2h (0.7x)',
        'bg_8h' => 'Background 8h (0.6x)',
        'batch' => 'Batch (0.5x)',
        'flex' => 'Flex',
        'priority' => 'Priority',
    ];

    /** @return array<string, string> */
    public static function complexityTierOptions(): array
    {
        $options = [];
        foreach (ComplexityTier::cases() as $tier) {
            $options[$tier->value] = OptionLabels::label($tier->value);
        }

        return $options;
    }

    /** @return array<string, string> */
    public static function purposeOptions(): array
    {
        $options = [];
        foreach (OperationPurpose::cases() as $purpose) {
            $options[$purpose->value] = $purpose->value;
        }

        return $options;
    }

    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('controllm::controllm.ui.scope_priority'))
                    ->schema([
                        Select::make('scope_key')
                            ->label(__('controllm::controllm.ui.scope'))
                            ->options(static fn (): array => ControLlmPlugin::get()->getPromptScopePresentation()->scopeOptions())
                            ->default('any')
                            ->required(),
                        TextInput::make('purpose')
                            ->label(__('controllm::controllm.ui.purpose'))
                            ->datalist(array_keys(self::purposeOptions()))
                            ->required()
                            ->maxLength(64),
                        Select::make('complexity_tier')
                            ->label(__('controllm::controllm.ui.complexity_tier'))
                            ->options(self::complexityTierOptions())
                            ->default(ComplexityTier::Any->value)
                            ->required(),
                        TextInput::make('priority')
                            ->label(__('controllm::controllm.ui.priority_lower_higher'))
                            ->numeric()
                            ->integer()
                            ->default(0)
                            ->required()
                            ->rules([
                                static fn (Get $get, ?LlmRoutingPolicy $record): mixed => Rule::unique(SchemaTables::table('routing_policies'), 'priority')
                                    ->where(static function (QueryBuilder $query) use ($get): QueryBuilder {
                                        $scopeKey = is_scalar($get('scope_key')) ? (string) $get('scope_key') : '';
                                        $purpose = is_scalar($get('purpose')) ? (string) $get('purpose') : '';
                                        $tier = is_scalar($get('complexity_tier')) ? (string) $get('complexity_tier') : '';

                                        return $query
                                            ->where('scope_key', $scopeKey)
                                            ->where('purpose', $purpose)
                                            ->where('complexity_tier', $tier);
                                    })
                                    ->ignore($record?->id),
                            ]),
                        Toggle::make('is_active')
                            ->label(__('controllm::controllm.ui.active'))
                            ->default(true)
                            ->required(),
                    ])
                    ->columns(2),

                Section::make(__('controllm::controllm.ui.model_channel_execution_mode'))
                    ->schema([
                        Select::make('model_id')
                            ->label(__('controllm::controllm.ui.llm_model'))
                            ->options(static function (?LlmRoutingPolicy $record): array {
                                $query = LlmModel::query()
                                    ->where('is_active', true);

                                if ($record !== null) {
                                    $query->orWhere('id', $record->model_id);
                                }

                                $base = $query->getQuery();
                                $base->orderBy('sort_order')->orderBy('model_key');

                                return $query
                                    ->get(['id', 'model_key', 'display_name'])
                                    ->mapWithKeys(static fn (LlmModel $model): array => [
                                        $model->id => "{$model->model_key} — {$model->display_name}",
                                    ])
                                    ->all();
                            })
                            ->searchable()
                            ->live()
                            ->required(),
                        TextInput::make('preferred_execution_via')
                            ->label(__('controllm::controllm.ui.preferred_channel'))
                            ->datalist(array_keys(self::EXECUTION_VIA))
                            ->placeholder(__('controllm::controllm.ui.any_available_channel'))
                            ->maxLength(64)
                            ->nullable(),
                        Select::make('pinned_account_id')
                            ->label(__('controllm::controllm.ui.pinned_account_optional'))
                            ->options(static function (): array {
                                $query = LlmAccount::query();
                                $query->getQuery()->orderBy('label');

                                return $query->pluck('label', 'id')->all();
                            })
                            ->searchable()
                            ->placeholder(__('controllm::controllm.ui.auto_select_by_quota_and_balance'))
                            ->nullable(),
                        Select::make('input_mode')
                            ->label(__('controllm::controllm.ui.input_mode'))
                            ->options(OptionLabels::translate(self::INPUT_MODES))
                            ->default('windowed_structured')
                            ->required(),
                        Select::make('service_tier')
                            ->label(__('controllm::controllm.ui.service_tier'))
                            ->options(OptionLabels::translate(self::SERVICE_TIERS))
                            ->default('standard')
                            ->required(),
                        Select::make('effort')
                            ->label(__('controllm::controllm.ui.reasoning_effort'))
                            ->options(static function (Get $get): array {
                                $modelId = $get('model_id');
                                if (! is_numeric($modelId)) {
                                    return OptionLabels::translate(LlmModelForm::EFFORTS);
                                }

                                $model = LlmModel::query()->find((int) $modelId);
                                if ($model === null || $model->allowed_efforts === []) {
                                    return OptionLabels::translate(LlmModelForm::EFFORTS);
                                }

                                $options = [];
                                foreach ($model->allowed_efforts as $allowed) {
                                    $options[$allowed] = OptionLabels::label($allowed, LlmModelForm::EFFORTS[$allowed] ?? $allowed);
                                }

                                return $options;
                            })
                            ->placeholder(__('controllm::controllm.ui.model_default'))
                            ->nullable()
                            ->rules([
                                static fn (Get $get): Closure => static function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                                    if ($value === null || $value === '') {
                                        return;
                                    }

                                    $modelId = $get('model_id');
                                    if (! is_numeric($modelId)) {
                                        return;
                                    }

                                    $model = LlmModel::query()->find((int) $modelId);
                                    if ($model === null || ! is_scalar($value)) {
                                        return;
                                    }

                                    $effort = (string) $value;
                                    if (! in_array($effort, $model->allowed_efforts, true)) {
                                        $allowed = implode(', ', $model->allowed_efforts);
                                        $fail(__('controllm::controllm.ui.bad_effort', ['model' => $model->model_key, 'effort' => $effort, 'allowed' => $allowed]));
                                    }
                                },
                            ]),
                    ])
                    ->columns(2),

                Section::make(__('controllm::controllm.ui.page_cost_vision_constraints'))
                    ->schema([
                        TextInput::make('criteria.min_pages')
                            ->label(__('controllm::controllm.ui.min_pages'))
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->nullable(),
                        TextInput::make('criteria.max_pages')
                            ->label(__('controllm::controllm.ui.max_pages'))
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->nullable()
                            ->rules([
                                static fn (Get $get): Closure => static function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                                    $minPages = $get('criteria.min_pages');
                                    if (is_numeric($minPages) && is_numeric($value) && (int) $value < (int) $minPages) {
                                        $fail(__('controllm::controllm.ui.invalid_page_range'));
                                    }
                                },
                            ]),
                        TextInput::make('max_output_tokens')
                            ->label(__('controllm::controllm.ui.max_output_tokens'))
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->nullable(),
                        TextInput::make('max_cost_usd_micros')
                            ->label(__('controllm::controllm.ui.max_cost_per_call_microusd'))
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->nullable(),
                        Toggle::make('criteria.requires_raw_pdf_vision')
                            ->label(__('controllm::controllm.ui.requires_native_pdf_vision'))
                            ->default(false)
                            ->required(),
                    ])
                    ->columns(2),
            ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function sanitizePayload(array $data): array
    {
        $criteria = is_array($data['criteria'] ?? null) ? $data['criteria'] : [];

        foreach (['min_pages', 'max_pages'] as $key) {
            if (! array_key_exists($key, $criteria)) {
                continue;
            }
            $value = $criteria[$key];
            if ($value === null || (is_string($value) && trim($value) === '')) {
                unset($criteria[$key]);
            } elseif (is_numeric($value)) {
                $criteria[$key] = (int) $value;
            }
        }

        if (array_key_exists('requires_raw_pdf_vision', $criteria)) {
            $criteria['requires_raw_pdf_vision'] = (bool) $criteria['requires_raw_pdf_vision'];
        }

        $data['criteria'] = $criteria;

        return $data;
    }
}
