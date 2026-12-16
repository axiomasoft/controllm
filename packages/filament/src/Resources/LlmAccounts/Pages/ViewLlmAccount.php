<?php

declare(strict_types=1);

namespace ControLlm\Filament\Resources\LlmAccounts\Pages;

use ControLlm\Filament\Resources\LlmAccounts\Actions\ActivateLlmAccountUiAction;
use ControLlm\Filament\Resources\LlmAccounts\Actions\RecordAccountTopUpUiAction;
use ControLlm\Filament\Resources\LlmAccounts\LlmAccountResource;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;
use Override;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final class ViewLlmAccount extends ViewRecord
{
    #[Override]
    protected static string $resource = LlmAccountResource::class;

    #[Override]
    protected function getHeaderActions(): array
    {
        return [
            ActivateLlmAccountUiAction::make(),
            RecordAccountTopUpUiAction::make(),
            EditAction::make(),
        ];
    }
}
