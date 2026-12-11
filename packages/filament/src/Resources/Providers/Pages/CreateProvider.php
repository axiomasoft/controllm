<?php

declare(strict_types=1);

namespace ControLlm\Filament\Resources\Providers\Pages;

use ControLlm\Filament\Resources\Providers\ProviderResource;
use Filament\Resources\Pages\CreateRecord;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final class CreateProvider extends CreateRecord
{
    protected static string $resource = ProviderResource::class;
}
