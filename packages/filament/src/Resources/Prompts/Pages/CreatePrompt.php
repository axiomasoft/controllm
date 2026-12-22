<?php

declare(strict_types=1);

namespace ControLlm\Filament\Resources\Prompts\Pages;

use ControLlm\Filament\Resources\Prompts\PromptResource;
use Filament\Resources\Pages\CreateRecord;
use Override;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final class CreatePrompt extends CreateRecord
{
    protected static string $resource = PromptResource::class;

    #[Override]
    public function getTitle(): string
    {
        return __('controllm::controllm.titles.create_prompt');
    }
}
