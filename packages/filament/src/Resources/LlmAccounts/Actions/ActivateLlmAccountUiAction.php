<?php

declare(strict_types=1);

namespace ControLlm\Filament\Resources\LlmAccounts\Actions;

use ControLlm\Application\Actions\ActivateLlmAccountAction;
use ControLlm\Filament\Internal\OptionLabels;
use ControLlm\Filament\Resources\LlmAccounts\LlmAccountResource;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Auth;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final class ActivateLlmAccountUiAction
{
    public static function make(): Action
    {
        return Action::make('activate_account')
            ->label(__('controllm::controllm.ui.activate'))
            ->icon(Heroicon::OutlinedPlay)
            ->color('success')
            ->modalHeading(__('controllm::controllm.ui.activate_llm_account'))
            ->modalDescription(__('controllm::controllm.ui.resume_help'))
            ->modalSubmitActionLabel(__('controllm::controllm.ui.activate'))
            ->visible(static fn (?LlmAccount $record): bool => $record instanceof LlmAccount
                && LlmAccountResource::canEdit($record)
                && ($record->status !== 'active' || ! $record->locally_enabled))
            ->authorize(static fn (?LlmAccount $record): bool => $record instanceof LlmAccount && LlmAccountResource::canEdit($record))
            ->schema([
                Textarea::make('reason')
                    ->label(__('controllm::controllm.ui.activation_reason'))
                    ->default(__('controllm::controllm.ui.balance_topped_up'))
                    ->required()
                    ->maxLength(500)
                    ->rows(2),
                Checkbox::make('resume_paused_analysis')
                    ->label(__('controllm::controllm.ui.resume_paused_host_scopes'))
                    ->default(true),
            ])
            ->action(static function (LlmAccount $record, array $data): void {
                $user = Auth::user();
                $identifier = $user instanceof Authenticatable ? $user->getAuthIdentifier() : null;
                $actor = is_scalar($identifier) ? 'user:'.(string) $identifier : 'operator';
                $actorId = is_int($identifier) ? $identifier : null;

                $reason = is_scalar($data['reason'] ?? null) ? trim((string) $data['reason']) : __('controllm::controllm.ui.balance_topped_up');
                $resume = (bool) ($data['resume_paused_analysis'] ?? false);

                $updated = app(ActivateLlmAccountAction::class)->execute(
                    accountId: $record->id,
                    actor: $actor,
                    reason: $reason,
                    resumePausedAnalysis: $resume,
                    actorId: $actorId,
                );

                Notification::make()
                    ->success()
                    ->title(__('controllm::controllm.ui.account_activated'))
                    ->body(__('controllm::controllm.ui.activated', ['account' => $updated->label, 'status' => OptionLabels::label($updated->status)]))
                    ->send();
            });
    }
}
