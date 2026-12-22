<?php

declare(strict_types=1);

namespace ControLlm\Filament\Resources\LlmRoutingPolicies\Pages;

use ControLlm\Filament\Resources\LlmRoutingPolicies\LlmRoutingPolicyResource;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;
use Override;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final class ViewLlmRoutingPolicy extends ViewRecord
{
    protected static string $resource = LlmRoutingPolicyResource::class;

    #[Override]
    public function getTitle(): string
    {
        return __('controllm::controllm.titles.view_llm_routing_policy');
    }

    #[Override]
    protected function getHeaderActions(): array
    {
        return [
            EditAction::make(),
        ];
    }
}
