<?php

declare(strict_types=1);

namespace ControLlm\Filament\Resources\LlmModels;

use BackedEnum;
use ControLlm\Filament\ControLlmPlugin;
use ControLlm\Filament\Internal\ControLlmSurfaceGate;
use ControLlm\Filament\Resources\LlmModels\Pages\CreateLlmModel;
use ControLlm\Filament\Resources\LlmModels\Pages\EditLlmModel;
use ControLlm\Filament\Resources\LlmModels\Pages\ListLlmModels;
use ControLlm\Filament\Resources\LlmModels\Schemas\LlmModelForm;
use ControLlm\Filament\Resources\LlmModels\Tables\LlmModelsTable;
use ControLlm\Infrastructure\Eloquent\LlmModel;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use Override;
use Packman\Attributes\Api;
use UnitEnum;

#[Api(since: '1.0')]
final class LlmModelResource extends Resource
{
    protected static ?string $slug = 'ai/llm-models';

    protected static ?string $model = LlmModel::class;

    protected static ?int $navigationSort = 20;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCpuChip;

    protected static ?string $recordTitleAttribute = 'display_name';

    #[Override]
    public static function getModelLabel(): string
    {
        return __('controllm::controllm.ui.resource_llm_model');
    }

    #[Override]
    public static function getPluralModelLabel(): string
    {
        return __('controllm::controllm.navigation.models');
    }

    #[Override]
    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return ControLlmPlugin::get()->getNavigationGroup();
    }

    #[Override]
    public static function getNavigationLabel(): string
    {
        return __('controllm::controllm.navigation.models');
    }

    #[Override]
    public static function canViewAny(): bool
    {
        return ControLlmSurfaceGate::allows('llm_model.viewAny');
    }

    #[Override]
    public static function canCreate(): bool
    {
        return ControLlmSurfaceGate::allows('llm_model.create');
    }

    #[Override]
    public static function canEdit(Model $record): bool
    {
        return ControLlmSurfaceGate::allows('llm_model.update', $record);
    }

    #[Override]
    public static function getDeleteAnyAuthorizationResponse(): Response
    {
        return Response::deny();
    }

    #[Override]
    public static function form(Schema $schema): Schema
    {
        return LlmModelForm::configure($schema);
    }

    #[Override]
    public static function table(Table $table): Table
    {
        return LlmModelsTable::configure($table);
    }

    /** @return array<string, PageRegistration> */
    #[Override]
    public static function getPages(): array
    {
        return [
            'index' => ListLlmModels::route('/'),
            'create' => CreateLlmModel::route('/create'),
            'edit' => EditLlmModel::route('/{record}/edit'),
        ];
    }
}
