<?php

declare(strict_types=1);

namespace ControLlm\Filament\Resources\LlmAccounts\Actions;

use Closure;
use ControLlm\Application\Actions\RecordAccountTopUpAction;
use ControLlm\Filament\Resources\LlmAccounts\LlmAccountResource;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final class RecordAccountTopUpUiAction
{
    public static function make(): Action
    {
        return Action::make('record_top_up')
            ->label('Record Top-Up')
            ->icon(Heroicon::OutlinedBanknotes)
            ->color('success')
            ->modalHeading('Record LLM Account Balance Top-Up')
            ->modalDescription('Atomically increments deposited credit, appends credit_top_up ledger entry, and clears balance_exhausted holds.')
            ->modalSubmitActionLabel('Record')
            ->visible(static fn (?LlmAccount $record): bool => $record instanceof LlmAccount && $record->billing_mode !== 'subscription_quota' && LlmAccountResource::canEdit($record))
            ->authorize(static fn (?LlmAccount $record): bool => $record instanceof LlmAccount && $record->billing_mode !== 'subscription_quota' && LlmAccountResource::canEdit($record))
            ->schema([
                Hidden::make('submission_id')
                    ->default(static fn (): string => (string) Str::uuid7())
                    ->required()
                    ->uuid(),
                TextInput::make('amount_usd')
                    ->label('Top-up amount (USD)')
                    ->placeholder('50.00')
                    ->required()
                    ->regex('/^\d+(\.\d{1,6})?$/')
                    ->rules([
                        static fn (): Closure => static function (string $attribute, mixed $value, Closure $fail): void {
                            if (! is_string($value) || ! is_numeric(trim($value)) || bccomp(trim($value), '0', 6) <= 0) {
                                $fail('Top-up amount must be strictly greater than 0 USD.');
                            }
                        },
                    ]),
                Textarea::make('reason')
                    ->label('Reason / payment reference')
                    ->required()
                    ->maxLength(500)
                    ->rows(3),
            ])
            ->action(static function (LlmAccount $record, array $data): void {
                $user = Auth::user();
                $identifier = $user instanceof Authenticatable ? $user->getAuthIdentifier() : null;
                $actor = is_scalar($identifier) ? 'user:'.(string) $identifier : 'operator';

                $amountUsd = is_scalar($data['amount_usd'] ?? null) ? trim((string) $data['amount_usd']) : '';
                $reason = is_scalar($data['reason'] ?? null) ? trim((string) $data['reason']) : '';
                $submissionId = is_string($data['submission_id'] ?? null) && trim($data['submission_id']) !== ''
                    ? trim($data['submission_id'])
                    : null;

                $updated = app(RecordAccountTopUpAction::class)->executeUsd(
                    accountId: $record->id,
                    amountUsd: $amountUsd,
                    actor: $actor,
                    reason: $reason,
                    submissionId: $submissionId,
                );

                $remaining = $updated->estimatedRemainingMicros();
                $remainingFormatted = $remaining === null ? '—' : '$'.bcdiv((string) $remaining, '1000000', 2);

                Notification::make()
                    ->success()
                    ->title('Top-up recorded')
                    ->body("Account '{$updated->label}': estimated remaining {$remainingFormatted}, status {$updated->status}.")
                    ->send();
            });
    }
}
