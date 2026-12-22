<?php

declare(strict_types=1);

namespace ControLlm\Filament\Resources\Providers\Pages;

use ControLlm\Filament\Resources\Providers\ProviderResource;
use ControLlm\Filament\Resources\Providers\Schemas\ProviderForm;
use ControLlm\Infrastructure\Eloquent\Provider;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Override;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final class EditProvider extends EditRecord
{
    protected static string $resource = ProviderResource::class;

    #[Override]
    public function getTitle(): string
    {
        return __('controllm::controllm.titles.edit_provider');
    }

    #[Override]
    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    #[Override]
    protected function mutateFormDataBeforeFill(array $data): array
    {
        if (is_array($data['connection_config'] ?? null)) {
            $data['connection_config'] = ProviderForm::editableConnectionConfig($data['connection_config']);
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    #[Override]
    protected function mutateFormDataBeforeSave(array $data): array
    {
        $provider = $this->getRecord();
        if ($provider instanceof Provider) {
            $submitted = is_array($data['connection_config'] ?? null) ? $data['connection_config'] : [];
            $data['connection_config'] = ProviderForm::mergeConnectionConfig(
                $provider->connection_config->all(),
                $submitted,
            );
        }

        return $data;
    }
}
