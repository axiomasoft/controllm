<?php

declare(strict_types=1);

namespace ControLlm\Filament\Resources\LlmAccounts\Pages;

use ControLlm\Filament\Resources\LlmAccounts\Actions\RecordAccountTopUpUiAction;
use ControLlm\Filament\Resources\LlmAccounts\LlmAccountResource;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use ControLlm\Infrastructure\Repositories\Catalog\ExecutionTargetRepository;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;
use Override;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final class EditLlmAccount extends EditRecord
{
    #[Override]
    protected static string $resource = LlmAccountResource::class;

    #[Override]
    protected function getHeaderActions(): array
    {
        return [
            RecordAccountTopUpUiAction::make(),
            ViewAction::make(),
            DeleteAction::make(),
        ];
    }

    protected function afterSave(): void
    {
        /** @var LlmAccount $record */
        $record = $this->getRecord();
        app(ExecutionTargetRepository::class)->provisionDirectApi(accountId: $record->id);
    }
}
