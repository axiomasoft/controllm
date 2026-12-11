<?php

declare(strict_types=1);

namespace ControLlm\Filament\Resources\Providers\Pages;

use ControLlm\Filament\Resources\Providers\ProviderResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Override;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final class EditProvider extends EditRecord
{
    protected static string $resource = ProviderResource::class;

    #[Override]
    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }
}
