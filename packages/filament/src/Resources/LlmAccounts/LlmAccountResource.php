<?php

declare(strict_types=1);

namespace ControLlm\Filament\Resources\LlmAccounts;

use BackedEnum;
use ControLlm\Filament\ControLlmPlugin;
use ControLlm\Filament\Internal\ControLlmSurfaceGate;
use ControLlm\Filament\Resources\LlmAccounts\Pages\CreateLlmAccount;
use ControLlm\Filament\Resources\LlmAccounts\Pages\EditLlmAccount;
use ControLlm\Filament\Resources\LlmAccounts\Pages\ListLlmAccounts;
use ControLlm\Filament\Resources\LlmAccounts\Pages\ViewLlmAccount;
use ControLlm\Filament\Resources\LlmAccounts\RelationManagers\QuotaSnapshotsRelationManager;
use ControLlm\Filament\Resources\LlmAccounts\Schemas\LlmAccountForm;
use ControLlm\Filament\Resources\LlmAccounts\Schemas\LlmAccountInfolist;
use ControLlm\Filament\Resources\LlmAccounts\Tables\LlmAccountsTable;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\RelationManagers\RelationManager;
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
final class LlmAccountResource extends Resource
{
    protected static ?string $slug = 'ai/llm-accounts';

    protected static ?string $model = LlmAccount::class;

    protected static ?int $navigationSort = 30;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedKey;

    protected static ?string $recordTitleAttribute = 'label';

    #[Override]
    public static function getModelLabel(): string
    {
        return __('controllm::controllm.ui.resource_llm_account');
    }

    #[Override]
    public static function getPluralModelLabel(): string
    {
        return __('controllm::controllm.navigation.accounts');
    }

    #[Override]
    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return ControLlmPlugin::get()->getNavigationGroup();
    }

    #[Override]
    public static function getNavigationLabel(): string
    {
        return __('controllm::controllm.navigation.accounts');
    }

    #[Override]
    public static function canViewAny(): bool
    {
        return ControLlmSurfaceGate::allows('llm_account.viewAny');
    }

    #[Override]
    public static function canView(Model $record): bool
    {
        return ControLlmSurfaceGate::allows('llm_account.view', $record);
    }

    #[Override]
    public static function canCreate(): bool
    {
        return ControLlmSurfaceGate::allows('llm_account.create');
    }

    #[Override]
    public static function canEdit(Model $record): bool
    {
        return ControLlmSurfaceGate::allows('llm_account.update', $record);
    }

    #[Override]
    public static function getDeleteAnyAuthorizationResponse(): Response
    {
        return Response::deny();
    }

    #[Override]
    public static function form(Schema $schema): Schema
    {
        return LlmAccountForm::configure($schema);
    }

    #[Override]
    public static function infolist(Schema $schema): Schema
    {
        return LlmAccountInfolist::configure($schema);
    }

    #[Override]
    public static function table(Table $table): Table
    {
        return LlmAccountsTable::configure($table);
    }

    /** @return array<int, class-string<RelationManager>> */
    #[Override]
    public static function getRelations(): array
    {
        return [
            QuotaSnapshotsRelationManager::class,
        ];
    }

    /** @return array<string, PageRegistration> */
    #[Override]
    public static function getPages(): array
    {
        return [
            'index' => ListLlmAccounts::route('/'),
            'create' => CreateLlmAccount::route('/create'),
            'view' => ViewLlmAccount::route('/{record}'),
            'edit' => EditLlmAccount::route('/{record}/edit'),
        ];
    }
}
