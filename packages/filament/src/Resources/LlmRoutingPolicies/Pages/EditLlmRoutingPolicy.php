<?php

declare(strict_types=1);

namespace ControLlm\Filament\Resources\LlmRoutingPolicies\Pages;

use ControLlm\Filament\Resources\LlmRoutingPolicies\LlmRoutingPolicyResource;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;
use Override;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final class EditLlmRoutingPolicy extends EditRecord
{
    protected static string $resource = LlmRoutingPolicyResource::class;

    #[Override]
    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
            DeleteAction::make(),
        ];
    }
}
