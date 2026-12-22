<?php

declare(strict_types=1);

namespace ControLlm\Filament\Resources\Prompts\Pages;

use ControLlm\Filament\Resources\Prompts\PromptResource;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;
use Override;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final class ViewPrompt extends ViewRecord
{
    protected static string $resource = PromptResource::class;

    #[Override]
    public function getTitle(): string
    {
        return __('controllm::controllm.titles.view_prompt');
    }

    #[Override]
    protected function getHeaderActions(): array
    {
        return [
            EditAction::make(),
        ];
    }
}
