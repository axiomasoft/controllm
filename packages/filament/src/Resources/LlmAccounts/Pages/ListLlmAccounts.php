<?php

declare(strict_types=1);

namespace ControLlm\Filament\Resources\LlmAccounts\Pages;

use ControLlm\Filament\Resources\LlmAccounts\LlmAccountResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Override;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final class ListLlmAccounts extends ListRecords
{
    #[Override]
    protected static string $resource = LlmAccountResource::class;

    #[Override]
    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
