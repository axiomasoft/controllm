<?php

declare(strict_types=1);

namespace ControLlm\Filament\Resources\Prompts\Pages;

use ControLlm\Filament\Resources\Prompts\PromptResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Override;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final class ListPrompts extends ListRecords
{
    #[Override]
    protected static string $resource = PromptResource::class;

    #[Override]
    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
