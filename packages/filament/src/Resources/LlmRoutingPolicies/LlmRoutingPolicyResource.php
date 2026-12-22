<?php

declare(strict_types=1);

namespace ControLlm\Filament\Resources\LlmRoutingPolicies;

use BackedEnum;
use ControLlm\Filament\ControLlmPlugin;
use ControLlm\Filament\Internal\ControLlmSurfaceGate;
use ControLlm\Filament\Resources\LlmRoutingPolicies\Pages\CreateLlmRoutingPolicy;
use ControLlm\Filament\Resources\LlmRoutingPolicies\Pages\EditLlmRoutingPolicy;
use ControLlm\Filament\Resources\LlmRoutingPolicies\Pages\ListLlmRoutingPolicies;
use ControLlm\Filament\Resources\LlmRoutingPolicies\Pages\ViewLlmRoutingPolicy;
use ControLlm\Filament\Resources\LlmRoutingPolicies\Schemas\LlmRoutingPolicyForm;
use ControLlm\Filament\Resources\LlmRoutingPolicies\Tables\LlmRoutingPoliciesTable;
use ControLlm\Infrastructure\Eloquent\LlmRoutingPolicy;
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
final class LlmRoutingPolicyResource extends Resource
{
    protected static ?string $slug = 'ai/llm-routing-policies';

    protected static ?string $model = LlmRoutingPolicy::class;

    protected static ?int $navigationSort = 10;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowsRightLeft;

    #[Override]
    public static function getModelLabel(): string
    {
        return __('controllm::controllm.ui.resource_llm_routing_policy');
    }

    #[Override]
    public static function getPluralModelLabel(): string
    {
        return __('controllm::controllm.navigation.policies');
    }

    #[Override]
    public static function getNavigationGroup(): string|UnitEnum|null
    {
        return ControLlmPlugin::get()->getRoutingNavigationGroup();
    }

    #[Override]
    public static function getNavigationLabel(): string
    {
        return __('controllm::controllm.navigation.policies');
    }

    #[Override]
    public static function canViewAny(): bool
    {
        return ControLlmSurfaceGate::allows('llm_routing_policy.viewAny');
    }

    #[Override]
    public static function canView(Model $record): bool
    {
        return ControLlmSurfaceGate::allows('llm_routing_policy.view', $record);
    }

    #[Override]
    public static function canCreate(): bool
    {
        return ControLlmSurfaceGate::allows('llm_routing_policy.create');
    }

    #[Override]
    public static function canEdit(Model $record): bool
    {
        return ControLlmSurfaceGate::allows('llm_routing_policy.update', $record);
    }

    #[Override]
    public static function getDeleteAnyAuthorizationResponse(): Response
    {
        return Response::deny();
    }

    #[Override]
    public static function form(Schema $schema): Schema
    {
        return LlmRoutingPolicyForm::configure($schema);
    }

    #[Override]
    public static function table(Table $table): Table
    {
        return LlmRoutingPoliciesTable::configure($table);
    }

    /** @return array<string, PageRegistration> */
    #[Override]
    public static function getPages(): array
    {
        return [
            'index' => ListLlmRoutingPolicies::route('/'),
            'create' => CreateLlmRoutingPolicy::route('/create'),
            'view' => ViewLlmRoutingPolicy::route('/{record}'),
            'edit' => EditLlmRoutingPolicy::route('/{record}/edit'),
        ];
    }
}
