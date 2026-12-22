<?php

declare(strict_types=1);

namespace ControLlm\Filament\Resources\LlmModels\Pages;

use ControLlm\Filament\Resources\LlmModels\LlmModelResource;
use ControLlm\Filament\Resources\LlmModels\Schemas\LlmModelForm;
use Filament\Resources\Pages\CreateRecord;
use Override;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final class CreateLlmModel extends CreateRecord
{
    protected static string $resource = LlmModelResource::class;

    #[Override]
    public function getTitle(): string
    {
        return __('controllm::controllm.titles.create_llm_model');
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    #[Override]
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return LlmModelForm::sanitizePayload($data);
    }
}
