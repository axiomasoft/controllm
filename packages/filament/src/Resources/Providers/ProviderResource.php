<?php

declare(strict_types=1);

namespace ControLlm\Filament\Resources\Providers;

use BackedEnum;
use ControLlm\Filament\ControLlmPlugin;
use ControLlm\Filament\Internal\ControLlmSurfaceGate;
use ControLlm\Filament\Resources\Providers\Pages\CreateProvider;
use ControLlm\Filament\Resources\Providers\Pages\EditProvider;
use ControLlm\Filament\Resources\Providers\Pages\ListProviders;
use ControLlm\Filament\Resources\Providers\Schemas\ProviderForm;
use ControLlm\Filament\Resources\Providers\Tables\ProvidersTable;
use ControLlm\Infrastructure\Eloquent\Provider;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Override;
use Packman\Attributes\Api;
use UnitEnum;

#[Api(since: '1.0')]
final class ProviderResource extends Resource
{
    #[Override]
    protected static ?string $slug = 'ai/providers';

    #[Override]
    protected static ?string $model = Provider::class;

    #[Override]
    protected static ?int $navigationSort = 10;

    #[Override]
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleStack;

    #[Override]
    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return ControLlmPlugin::get()->getNavigationGroup();
    }

    #[Override]
    public static function getNavigationLabel(): string
    {
        return __('controllm::controllm.navigation.providers');
    }

    #[Override]
    public static function canViewAny(): bool
    {
        return ControLlmSurfaceGate::allows('provider.viewAny');
    }

    #[Override]
    public static function canCreate(): bool
    {
        return ControLlmSurfaceGate::allows('provider.create');
    }

    #[Override]
    public static function canEdit(Model $record): bool
    {
        return ControLlmSurfaceGate::allows('provider.update', $record);
    }

    #[Override]
    public static function canDelete(Model $record): bool
    {
        return ControLlmSurfaceGate::allows('provider.delete', $record);
    }

    #[Override]
    public static function form(Schema $schema): Schema
    {
        return ProviderForm::configure($schema);
    }

    #[Override]
    public static function table(Table $table): Table
    {
        return ProvidersTable::configure($table);
    }

    /** @return array<string, PageRegistration> */
    #[Override]
    public static function getPages(): array
    {
        return [
            'index' => ListProviders::route('/'),
            'create' => CreateProvider::route('/create'),
            'edit' => EditProvider::route('/{record}/edit'),
        ];
    }
}
