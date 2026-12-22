<?php

declare(strict_types=1);

namespace ControLlm\Filament\Resources\Prompts;

use BackedEnum;
use ControLlm\Filament\ControLlmPlugin;
use ControLlm\Filament\Internal\ControLlmSurfaceGate;
use ControLlm\Filament\Resources\Prompts\Pages\CreatePrompt;
use ControLlm\Filament\Resources\Prompts\Pages\EditPrompt;
use ControLlm\Filament\Resources\Prompts\Pages\ListPrompts;
use ControLlm\Filament\Resources\Prompts\Pages\ViewPrompt;
use ControLlm\Filament\Resources\Prompts\Schemas\PromptForm;
use ControLlm\Filament\Resources\Prompts\Schemas\PromptInfolist;
use ControLlm\Filament\Resources\Prompts\Tables\PromptsTable;
use ControLlm\Infrastructure\Eloquent\Prompt;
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
final class PromptResource extends Resource
{
    protected static ?string $slug = 'ai/prompts';

    protected static ?string $model = Prompt::class;

    protected static ?int $navigationSort = 10;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleStack;

    #[Override]
    public static function getModelLabel(): string
    {
        return __('controllm::controllm.ui.resource_prompt');
    }

    #[Override]
    public static function getPluralModelLabel(): string
    {
        return __('controllm::controllm.navigation.instructions');
    }

    #[Override]
    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return ControLlmPlugin::get()->getPromptNavigationGroup();
    }

    #[Override]
    public static function getNavigationLabel(): string
    {
        return __('controllm::controllm.navigation.instructions');
    }

    #[Override]
    public static function canViewAny(): bool
    {
        return ControLlmSurfaceGate::allows('prompt.viewAny');
    }

    #[Override]
    public static function canView(Model $record): bool
    {
        return ControLlmSurfaceGate::allows('prompt.view', $record);
    }

    #[Override]
    public static function canCreate(): bool
    {
        return ControLlmSurfaceGate::allows('prompt.create');
    }

    #[Override]
    public static function canEdit(Model $record): bool
    {
        return ControLlmSurfaceGate::allows('prompt.update', $record);
    }

    #[Override]
    public static function canDelete(Model $record): bool
    {
        return ControLlmSurfaceGate::allows('prompt.delete', $record);
    }

    #[Override]
    public static function getDeleteAnyAuthorizationResponse(): Response
    {
        return Response::deny();
    }

    #[Override]
    public static function form(Schema $schema): Schema
    {
        return PromptForm::configure($schema);
    }

    #[Override]
    public static function table(Table $table): Table
    {
        return PromptsTable::configure($table);
    }

    #[Override]
    public static function infolist(Schema $schema): Schema
    {
        return PromptInfolist::configure($schema);
    }

    /** @return array<string, PageRegistration> */
    #[Override]
    public static function getPages(): array
    {
        return [
            'index' => ListPrompts::route('/'),
            'create' => CreatePrompt::route('/create'),
            'view' => ViewPrompt::route('/{record}'),
            'edit' => EditPrompt::route('/{record}/edit'),
        ];
    }
}
