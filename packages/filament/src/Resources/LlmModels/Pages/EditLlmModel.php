<?php

declare(strict_types=1);

namespace ControLlm\Filament\Resources\LlmModels\Pages;

use ControLlm\Filament\Resources\LlmModels\LlmModelResource;
use ControLlm\Filament\Resources\LlmModels\Schemas\LlmModelForm;
use ControLlm\Infrastructure\Eloquent\LlmModel;
use Filament\Resources\Pages\EditRecord;
use Override;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final class EditLlmModel extends EditRecord
{
    #[Override]
    protected static string $resource = LlmModelResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    #[Override]
    protected function mutateFormDataBeforeSave(array $data): array
    {
        $model = $this->getRecord();
        if ($model instanceof LlmModel) {
            // Fields unknown to the form must survive. Submitted lists such as TTLs replace the whole list.
            foreach (['capabilities', 'pricing'] as $field) {
                $submitted = is_array($data[$field] ?? null) ? $data[$field] : [];
                $data[$field] = array_replace($model->{$field}, $submitted);
            }
        }

        return LlmModelForm::sanitizePayload($data);
    }
}
