<?php

declare(strict_types=1);

namespace ControLlm\Filament\Resources\LlmRoutingPolicies\Pages;

use ControLlm\Filament\Resources\LlmRoutingPolicies\LlmRoutingPolicyResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Override;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final class ListLlmRoutingPolicies extends ListRecords
{
    #[Override]
    protected static string $resource = LlmRoutingPolicyResource::class;

    #[Override]
    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
