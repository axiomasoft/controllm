<?php

declare(strict_types=1);

namespace ControLlm\Filament\Resources\LlmModels\Pages;

use ControLlm\Filament\Resources\LlmModels\LlmModelResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Override;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final class ListLlmModels extends ListRecords
{
    #[Override]
    protected static string $resource = LlmModelResource::class;

    #[Override]
    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
