<?php

declare(strict_types=1);

namespace ControLlm\Application\Routing;

use Carbon\CarbonImmutable;
use ControLlm\Application\Billing\AccountSpendWindowReader;
use ControLlm\Application\Billing\BudgetGuardPolicy;
use ControLlm\Application\Execution\ReceiptPolicies;
use ControLlm\Application\Providers\GeminiAssetReceiptPolicy;
use ControLlm\Configuration\ControLlmOptions;
use ControLlm\Contracts\Events\LlmAlertNotifier;
use ControLlm\Contracts\Events\LlmIncidentGateway;
use ControLlm\Contracts\Execution\HttpErrorClassifier;
use ControLlm\Contracts\Settings\RoutingSettingsProvider;
use ControLlm\Database\SchemaTables;
use ControLlm\Domain\Dto\Requests\ProviderErrorClassification;
use ControLlm\Domain\Dto\Requests\VerifiedReceipt;
use ControLlm\Domain\Dto\Routing\AllTargetsExhausted;
use ControLlm\Domain\Dto\Routing\TargetSelectionRequest;
use ControLlm\Domain\Enums\ProviderErrorKind;
use ControLlm\Domain\Enums\ReceiptOutcome;
use ControLlm\Errors\CurrencyConversionUnavailableException;
use ControLlm\Infrastructure\Database\DatabaseClock;
use ControLlm\Infrastructure\Eloquent\ExecutionTarget;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use ControLlm\Infrastructure\Eloquent\LlmAccountQuotaSnapshot;
use ControLlm\Infrastructure\Eloquent\LlmRoutingPolicy;
use ControLlm\Infrastructure\Repositories\Catalog\LlmAccountRepository;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Packman\Attributes\Internal;
use Throwable;

/**
 * Handles provider failure state transitions, billed-error receipts, route exhaustion incidents, and alerts.
 *
 * @internal
 */
#[Internal]
final readonly class FailureDispositionHandler
{
    private const int MAX_RETRY_HORIZON_SECONDS = 300;

    public function __construct(
        private LlmAccountRepository $accounts,
        private AccountSpendWindowReader $spendReader,
        private RoutingSettingsProvider $settings,
        private ReceiptPolicies $receiptPolicies,
        private ?LlmAlertNotifier $alerts = null,
        private ?LlmIncidentGateway $incidents = null,
        private ControLlmOptions $options = new ControLlmOptions,
        private BudgetGuardPolicy $budgetPolicy = new BudgetGuardPolicy,
    ) {}

    /**
     * Applies account/billing-group transitions for a provider failure and returns whether failover is eligible.
     *
     * @param  array<string, string|list<string>>  $headers
     */
    public function applyFailure(
        LlmAccount $account,
        string $providerCode,
        int $httpStatus,
        string $body,
        array $headers,
        CarbonImmutable $clock,
    ): bool {
        $classification = $this->classifyError($providerCode, $httpStatus, $body, $headers, $clock);
        $routingSettings = $this->settings->routing();
        $budgetSettings = $this->budgetPolicy->resolve($this->settings);

        if ($classification->pauseBillingGroup && $budgetSettings['gemini_prepay_auto_pause_on_402']) {
            $reason = $classification->providerCode ?? GeminiAssetReceiptPolicy::PREPAY_402_CODE;
            $groupId = $account->billing_group_id;
            $this->accounts->markBillingGroupBalanceExhausted($account->id, $reason, $groupId);

            $this->alerts?->notifyBillingGroupPaused(
                billingGroupId: $groupId !== null && $groupId !== '' ? $groupId : $account->id,
                affectedLabels: $this->affectedLabelsForPause($account, $groupId),
                reason: "HTTP {$httpStatus} ({$reason})",
            );
        } elseif ($classification->kind === ProviderErrorKind::BalanceExhausted) {
            $reason = $classification->providerCode ?? 'balance_exhausted';
            $this->accounts->markAccountBalanceExhausted($account->id, $reason);
            $this->alerts?->notifySpendGuardPaused(
                dedupKey: "balance_exhausted:{$account->id}",
                title: "Account {$account->label} balance exhausted",
                details: "HTTP {$httpStatus} ({$reason}) moved account to balance_exhausted.",
            );
        } elseif ($classification->kind === ProviderErrorKind::SpendLimitExceeded) {
            $reason = $classification->providerCode ?? 'spend_limit_exceeded';
            $this->accounts->markSpendLimitExceeded($account->id, $reason);
            $this->alerts?->notifySpendGuardPaused(
                dedupKey: "spend_limit:{$account->id}",
                title: "Account {$account->label} spend limit exceeded",
                details: "HTTP {$httpStatus} ({$reason}) moved account to spend_limit_exceeded.",
            );
        } elseif ($classification->kind === ProviderErrorKind::DailyQuotaExhausted) {
            $reason = $classification->providerCode ?? 'daily_quota_exhausted';
            $this->accounts->markStatus($account->id, 'quota_exhausted', $reason, self::nextPacificMidnight($clock));
        } elseif ($classification->kind === ProviderErrorKind::AuthExpired) {
            $reason = $classification->providerCode ?? 'auth_expired';
            $this->accounts->markStatus($account->id, 'auth_expired', $reason);
            $this->alerts?->notifySpendGuardPaused(
                dedupKey: "auth_expired:{$account->id}",
                title: "Account {$account->label} authentication expired",
                details: "HTTP {$httpStatus} ({$reason}) moved account to auth_expired.",
            );
        } elseif (in_array($classification->kind, [
            ProviderErrorKind::Unknown,
            ProviderErrorKind::Timeout,
            ProviderErrorKind::FileProcessing,
            ProviderErrorKind::ContextLengthExceeded,
            ProviderErrorKind::ClientRejected,
        ], true)) {
            return false;
        } elseif ($classification->kind->isTransient()) {
            $cooldownSeconds = max(1, $classification->retryAfterSeconds ?? $routingSettings['account_cooldown_default_seconds']);
            $this->accounts->applyTransientCooldown(
                accountId: $account->id,
                reason: $classification->providerCode ?? 'transient_cooldown',
                cooldownUntil: $clock->addSeconds($cooldownSeconds),
            );
        }

        if ($classification->kind->shouldDeactivateAccount()) {
            $this->pauseScopesIfNoActiveAccounts($account, $classification, $httpStatus, $clock);
        }

        return true;
    }

    public function handleBilledErrorReceipt(VerifiedReceipt $receipt, ?CarbonImmutable $now = null): void
    {
        if ($receipt->assessment->outcome !== ReceiptOutcome::BilledError) {
            return;
        }

        $context = $receipt->call->context;
        $account = $this->resolveAccountForReceipt($receipt);
        if ($account === null) {
            return;
        }

        $clock = ($now ?? DatabaseClock::now($this->db()))->utc();
        $headers = $receipt->assessment->retryAfterSeconds !== null
            ? ['Retry-After' => (string) $receipt->assessment->retryAfterSeconds]
            : [];
        $classification = $this->classifyError($context->provider, $receipt->status, $receipt->body, $headers, $clock);
        $routingSettings = $this->settings->routing();
        $budgetSettings = $this->budgetPolicy->resolve($this->settings);

        if ($classification->kind === ProviderErrorKind::BalanceExhausted
            && $this->hasPostClaimTopUp($receipt->call->authorization->physicalCallId, $account, $classification->pauseBillingGroup)) {
            return;
        }

        if ($classification->pauseBillingGroup && $budgetSettings['gemini_prepay_auto_pause_on_402']) {
            $groupId = $account->billing_group_id;
            $otherActiveExists = false;
            if ($groupId !== null && $groupId !== '') {
                $otherQuery = LlmAccount::on($this->options->connection)
                    ->where('billing_group_id', $groupId)
                    ->where('status', '!=', 'balance_exhausted');
                $otherActiveExists = $otherQuery->getQuery()->exists();
            }
            if ($account->status === 'balance_exhausted' && ! $otherActiveExists) {
                return;
            }
        } elseif ($classification->kind === ProviderErrorKind::BalanceExhausted) {
            if ($account->status === 'balance_exhausted') {
                return;
            }
        } elseif ($classification->kind === ProviderErrorKind::SpendLimitExceeded) {
            if ($account->status === 'spend_limit_exceeded') {
                return;
            }
        } elseif ($classification->kind === ProviderErrorKind::DailyQuotaExhausted) {
            if ($account->status === 'quota_exhausted') {
                return;
            }
        } elseif ($classification->kind === ProviderErrorKind::AuthExpired) {
            if ($account->status === 'auth_expired') {
                return;
            }
        } elseif (in_array($classification->kind, [ProviderErrorKind::TransientRateLimit, ProviderErrorKind::ServiceUnavailable], true)) {
            $cooldownSeconds = max(1, $classification->retryAfterSeconds ?? $routingSettings['account_cooldown_default_seconds']);
            if ($account->cooldown_until !== null && $account->cooldown_until->gte($clock->addSeconds($cooldownSeconds))) {
                return;
            }
        } else {
            return;
        }

        $this->applyFailure($account, $context->provider, $receipt->status, $receipt->body, $headers, $clock);
    }

    public function notifyRecoveryIfNeeded(string $accountLabel, string $modelKey): void
    {
        $resolvedIncident = false;
        if ($this->incidents !== null) {
            try {
                $resolvedIncident = $this->incidents->resolveAllRoutesExhausted();
            } catch (Throwable) {
                $resolvedIncident = false;
            }
        }

        $this->alerts?->notifyAllRoutesRecovered($accountLabel, $modelKey, force: $resolvedIncident);
    }

    /**
     * @param  EloquentCollection<int, LlmRoutingPolicy>  $policies
     * @param  EloquentCollection<int, ExecutionTarget>  $allTargets
     * @param  list<array{policy_id: int, target_id: string, account_id: string, reason: string}>  $rejections
     */
    public function handleAllExhausted(
        TargetSelectionRequest $request,
        EloquentCollection $policies,
        EloquentCollection $allTargets,
        array $rejections,
        CarbonImmutable $clock,
    ): AllTargetsExhausted {
        $nextRetryAt = $this->estimateNextRetryAt($allTargets, $clock);
        $pendingDocuments = 0;
        $pausedScopes = [];
        // A single document can exceed a limit even while other routes are usable.
        // Never infer a catalog-wide outage from the rejected candidates alone.
        $noSelectableAccounts = null;
        try {
            $noSelectableAccounts = ! $this->hasSelectableActiveAccounts($clock);
            if ($noSelectableAccounts && ! $this->hasNonDeactivatedAccounts() && $this->incidents !== null) {
                $pausedScopes = $this->incidents->pauseAnalysisScopes(
                    'No active LLM accounts available; automatic pause.',
                );
            }
        } catch (Throwable) {
        }

        if ($this->incidents !== null) {
            try {
                $pendingDocuments = $this->incidents->countPendingDocuments();
                $evidence = [
                    'scope_key' => $request->docType,
                    'purpose' => $request->purposeValue,
                    'tier' => $request->tierValue,
                    'page_count' => $request->pageCount,
                    'policy_count' => $policies->count(),
                    'rejection_count' => count($rejections),
                    'next_retry_at' => $nextRetryAt->toIso8601String(),
                ];
                if ($pausedScopes !== []) {
                    $evidence['paused_scopes'] = implode(',', $pausedScopes);
                }
                $this->incidents->openAllRoutesExhausted($evidence);
            } catch (Throwable) {
            }
        }

        $accountSummaries = $this->buildAccountSummaries();
        $this->alerts?->notifyAllRoutesExhausted($accountSummaries, $pendingDocuments, $nextRetryAt);

        return new AllTargetsExhausted(
            nextRetryAt: $nextRetryAt,
            diagnostics: [
                'no_selectable_accounts' => $noSelectableAccounts,
                'policy_count' => $policies->count(),
                'target_count' => $allTargets->count(),
                'rejections' => $rejections,
                'account_summaries' => $accountSummaries,
                'pending_documents' => $pendingDocuments,
                'paused_scopes' => $pausedScopes,
            ],
        );
    }

    /**
     * @param  EloquentCollection<int, ExecutionTarget>  $targets
     */
    public function estimateNextRetryAt(EloquentCollection $targets, CarbonImmutable $clock): CarbonImmutable
    {
        $candidate = $clock->addSeconds(self::MAX_RETRY_HORIZON_SECONDS);

        foreach ($targets as $target) {
            foreach ([$target->cooldown_until, $target->account?->cooldown_until] as $cooldown) {
                if ($cooldown !== null && $cooldown->gt($clock) && $cooldown->lt($candidate)) {
                    $candidate = $cooldown;
                }
            }

            if ($target->account !== null) {
                foreach ($target->account->quotaSnapshots as $snapshot) {
                    foreach ([$snapshot->cooldown_until, $snapshot->window_5h_resets_at] as $resetAt) {
                        if ($resetAt !== null && $resetAt->gt($clock) && $resetAt->lt($candidate)) {
                            $candidate = $resetAt;
                        }
                    }
                }
            }
        }

        return $candidate;
    }

    /**
     * @param  array<string, string|list<string>>  $headers
     */
    public function classifyError(
        string $providerCode,
        int $httpStatus,
        string $body,
        array $headers,
        CarbonImmutable $clock,
    ): ProviderErrorClassification {
        $policy = $this->receiptPolicies->for($providerCode);
        if ($policy instanceof HttpErrorClassifier) {
            return $policy->classifyHttpError($httpStatus, $body, $headers, $clock->getTimestamp());
        }

        return new ProviderErrorClassification(
            kind: $httpStatus === 402 ? ProviderErrorKind::BalanceExhausted : ProviderErrorKind::Unknown,
            providerCode: null,
            retryAfterSeconds: ProviderErrorClassification::parseRetryAfterSeconds($headers, $clock->getTimestamp()),
            pauseBillingGroup: $providerCode === 'gemini' && $httpStatus === 402,
            shouldFailFast: $httpStatus === 402,
        );
    }

    private function resolveAccountForReceipt(VerifiedReceipt $receipt): ?LlmAccount
    {
        $context = $receipt->call->context;
        $pinnedAccountId = $receipt->call->catalogAccountId ?? $context->catalogAccountId;
        if (is_string($pinnedAccountId) && $pinnedAccountId !== '') {
            if (! Str::isUuid($pinnedAccountId)) {
                return null;
            }
            $account = LlmAccount::on($this->options->connection)->with('provider')->find($pinnedAccountId);
            if ($account === null) {
                return null;
            }
            if ($account->provider->driver !== $context->provider && $account->provider->code !== $context->provider) {
                return null;
            }
            if ($account->execution_via === 'direct_api' && $account->budget_account_id !== $context->account) {
                return null;
            }

            return $account;
        }

        $connectionId = $context->options['connection_id'] ?? null;
        $remoteAccountId = $context->options['remote_account_id'] ?? null;

        $query = LlmAccount::on($this->options->connection)
            ->with('provider')
            ->where('budget_account_id', $context->account)
            ->whereHas('provider', static function ($q) use ($context): void {
                $q->where('driver', $context->provider)
                    ->orWhere('code', $context->provider);
            });

        if (is_string($connectionId) && $connectionId !== '') {
            $query->where('remote_connection_id', $connectionId);
        }
        if (is_string($remoteAccountId) && $remoteAccountId !== '') {
            $query->where('remote_account_id', $remoteAccountId);
        }

        $query->getQuery()->orderBy('id')->limit(2);
        /** @var EloquentCollection<int, LlmAccount> $matches */
        $matches = $query->get();

        return $matches->count() === 1 ? $matches->first() : null;
    }

    private function hasPostClaimTopUp(string $physicalCallId, LlmAccount $account, bool $checkBillingGroup): bool
    {
        $db = $this->db();
        $callsTable = SchemaTables::table('provider_calls', $db);
        $actionsTable = SchemaTables::table('financial_actions', $db);
        $accountsTable = SchemaTables::table('accounts', $db);

        $sendClaimedAt = $db->table($callsTable)
            ->where('physical_call_id', $physicalCallId)
            ->value('send_claimed_at');
        if (! is_string($sendClaimedAt)) {
            return false;
        }

        $groupId = $checkBillingGroup && $account->billing_group_id !== null && $account->billing_group_id !== ''
            ? $account->billing_group_id
            : null;

        return $db->table($actionsTable)
            ->where('action', 'credit_top_up')
            ->whereRaw('occurred_at > ?::timestamptz', [$sendClaimedAt])
            ->where(static function (Builder $query) use ($account, $groupId, $accountsTable): void {
                $query->whereRaw("details->>'llm_account_id' = ?", [$account->id])
                    ->orWhere(static function (Builder $legacy) use ($account): void {
                        $legacy->whereRaw("details->>'llm_account_id' IS NULL")
                            ->where('account_id', $account->budget_account_id);
                    });

                if ($groupId !== null) {
                    $query->orWhereRaw("details->>'billing_group_id' = ?", [$groupId])
                        ->orWhereIn('account_id', static function (Builder $sub) use ($groupId, $accountsTable): void {
                            $sub->select('budget_account_id')
                                ->from($accountsTable)
                                ->where('billing_group_id', $groupId);
                        });
                }
            })
            ->exists();
    }

    private function hasSelectableActiveAccounts(CarbonImmutable $clock): bool
    {
        $query = LlmAccount::on($this->options->connection);
        (new LlmAccount)->scopeSelectable($query);
        $query->where(static function ($sub) use ($clock): void {
            $sub->getQuery()->whereNull('cooldown_until')
                ->orWhere('cooldown_until', '<=', $clock);
        })->whereHas('provider', static fn ($sub) => $sub->where('is_active', true));

        return $query->getQuery()->exists();
    }

    private function hasNonDeactivatedAccounts(): bool
    {
        $query = LlmAccount::on($this->options->connection)
            ->where('locally_enabled', true)
            ->where('is_available_remote', true)
            ->where('status', 'active');
        $query->getQuery()->whereNotIn('billing_tier', [LlmAccount::BANNED_BILLING_TIER, 'unknown_unverified']);
        $query->whereHas('provider', static fn ($sub) => $sub->where('is_active', true));

        return $query->getQuery()->exists();
    }

    private function pauseScopesIfNoActiveAccounts(
        LlmAccount $account,
        ProviderErrorClassification $classification,
        int $httpStatus,
        CarbonImmutable $clock,
    ): void {
        if ($this->hasSelectableActiveAccounts($clock)) {
            return;
        }

        $reasonCode = $classification->providerCode ?? $classification->kind->value;
        $pauseReason = sprintf(
            'No active LLM accounts remain after %s (%s, HTTP %d).',
            $account->label,
            $reasonCode,
            $httpStatus,
        );

        $pausedScopes = [];
        if ($this->incidents !== null) {
            try {
                $pausedScopes = $this->incidents->pauseAnalysisScopes($pauseReason);
            } catch (Throwable) {
            }

            try {
                $evidence = [
                    'trigger_account_id' => $account->id,
                    'trigger_account_label' => $account->label,
                    'error_kind' => $classification->kind->value,
                    'error_code' => $reasonCode,
                    'http_status' => $httpStatus,
                    'occurred_at' => $clock->toIso8601String(),
                ];
                if ($pausedScopes !== []) {
                    $evidence['paused_scopes'] = implode(',', $pausedScopes);
                }
                $this->incidents->openAllRoutesExhausted($evidence);
            } catch (Throwable) {
            }
        }

        $scopesNote = $pausedScopes !== [] ? ' Paused scopes: '.implode(', ', $pausedScopes).'.' : '';
        $this->alerts?->notifySpendGuardPaused(
            dedupKey: 'no_active_llm_accounts',
            title: 'No active LLM accounts available',
            details: "Last active account '{$account->label}' deactivated (HTTP {$httpStatus}, {$reasonCode}).{$scopesNote}",
        );
    }

    /**
     * @return list<string>
     */
    private function buildAccountSummaries(): array
    {
        $accountsQuery = LlmAccount::on($this->options->connection)->with('quotaSnapshots');
        $accountsQuery->getQuery()->orderBy('label');
        $accounts = $accountsQuery->get();

        $summaries = [];
        foreach ($accounts as $account) {
            if ($account->billing_mode === 'metered_api') {
                try {
                    $remaining = $this->spendReader->accountRemainingMicros($account);
                    $remainingLabel = $remaining === null
                        ? 'n/a'
                        : '$'.bcdiv($remaining, '1000000', 2);
                } catch (CurrencyConversionUnavailableException) {
                    $remainingLabel = 'unconvertible';
                }
                $summaries[] = sprintf('%s [%s] remaining=%s', $account->label, $account->status, $remainingLabel);

                continue;
            }

            /** @var LlmAccountQuotaSnapshot|null $snap */
            $snap = $account->quotaSnapshots->first();
            $p5h = $snap?->window_5h_used_fraction !== null ? sprintf('%.0f%%', $snap->window_5h_used_fraction * 100) : '?';
            $p7d = $snap?->window_7d_used_fraction !== null ? sprintf('%.0f%%', $snap->window_7d_used_fraction * 100) : '?';
            $reset = $snap?->window_5h_resets_at?->toIso8601String() ?? 'n/a';
            $summaries[] = sprintf('%s [%s] 5h=%s 7d=%s reset=%s', $account->label, $account->status, $p5h, $p7d, $reset);
        }

        return $summaries;
    }

    /**
     * @return list<string>
     */
    private function affectedLabelsForPause(LlmAccount $account, ?string $groupId): array
    {
        if ($groupId !== null && $groupId !== '') {
            $groupQuery = LlmAccount::on($this->options->connection)->where('billing_group_id', $groupId);
            $groupQuery->getQuery()->orderBy('label');

            /** @var list<string> */
            return $groupQuery->pluck('label')->all();
        }

        return [$account->label];
    }

    private static function nextPacificMidnight(CarbonImmutable $now): CarbonImmutable
    {
        return $now->setTimezone('America/Los_Angeles')
            ->addDay()
            ->startOfDay()
            ->utc();
    }

    private function db(): Connection
    {
        return DB::connection($this->options->connection);
    }
}
