<?php

declare(strict_types=1);

namespace ControLlm\Filament\Resources\LlmAccounts\Pages;

use ControLlm\Filament\Resources\LlmAccounts\LlmAccountResource;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use ControLlm\Infrastructure\Repositories\Catalog\ExecutionTargetRepository;
use Filament\Resources\Pages\CreateRecord;
use Override;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final class CreateLlmAccount extends CreateRecord
{
    #[Override]
    protected static string $resource = LlmAccountResource::class;

    protected function afterCreate(): void
    {
        /** @var LlmAccount $record */
        $record = $this->getRecord();
        app(ExecutionTargetRepository::class)->provisionDirectApi(accountId: $record->id);
    }
}
