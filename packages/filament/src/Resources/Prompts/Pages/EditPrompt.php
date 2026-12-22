<?php

declare(strict_types=1);

namespace ControLlm\Filament\Resources\Prompts\Pages;

use ControLlm\Filament\Resources\Prompts\PromptResource;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;
use Override;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final class EditPrompt extends EditRecord
{
    protected static string $resource = PromptResource::class;

    #[Override]
    public function getTitle(): string
    {
        return __('controllm::controllm.titles.edit_prompt');
    }

    #[Override]
    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
            DeleteAction::make(),
        ];
    }
}
