<?php

declare(strict_types=1);

namespace ControLlm\Infrastructure\Repositories\Request;

use Carbon\CarbonImmutable;
use ControLlm\Application\Billing\AccountSpendWindowReader;
use ControLlm\Application\Billing\BudgetGuardPolicy;
use ControLlm\Application\Billing\UsdCurrencyConverter;
use ControLlm\Application\Execution\ProviderCodecs;
use ControLlm\Application\Execution\ProviderFailureFacts;
use ControLlm\Application\Execution\ProviderOperationPlan;
use ControLlm\Application\Execution\ProviderTransportOutcome;
use ControLlm\Application\Execution\ProviderWireRequest;
use ControLlm\Application\Execution\ReceiptStore;
use ControLlm\Application\Providers\GeminiAssetReceiptPolicy;
use ControLlm\Application\Routing\Policies\DefaultRetryEligibilityPolicy;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Configuration\ControLlmOptions;
use ControLlm\Configuration\LocksOptions;
use ControLlm\Configuration\ReceiptsOptions;
use ControLlm\Contracts\Execution\RetryEligibilityPolicy;
use ControLlm\Contracts\Settings\RoutingSettingsProvider;
use ControLlm\Database\SchemaTables;
use ControLlm\Domain\Dto\Requests\AuthorizedProviderOperation;
use ControLlm\Domain\Dto\Requests\CostMath;
use ControLlm\Domain\Dto\Requests\FinancialAmount;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\PricingSnapshot;
use ControLlm\Domain\Dto\Requests\ProviderCall;
use ControLlm\Domain\Dto\Requests\ProviderOperationIds;
use ControLlm\Domain\Dto\Requests\ProviderUsage;
use ControLlm\Domain\Dto\Requests\ReceiptAssessment;
use ControLlm\Domain\Dto\Requests\RequestIdentity;
use ControLlm\Domain\Dto\Requests\VerifiedReceipt;
use ControLlm\Domain\Dto\Routing\RetryCandidate;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Domain\Enums\ReceiptOutcome;
use ControLlm\Domain\Enums\StaleReservationRelease;
use ControLlm\Errors\CurrencyConversionUnavailableException;
use ControLlm\Errors\OperationDenied;
use ControLlm\Infrastructure\Database\DatabaseClock;
use ControLlm\Infrastructure\Database\TransactionGuard;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use ControLlm\Infrastructure\Eloquent\LlmModel;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use Packman\Attributes\Api;
use Psr\Log\LoggerInterface;

/**
 * Generic request and physical-call ledger repository. Owns no host business tables.
 */
#[Api(since: '1.0')]
final readonly class RequestRepository
{
    public function __construct(
        private FinancialReservationRepository $finance,
        private ControLlmOptions $options = new ControLlmOptions,
        private ?ReceiptsOptions $receiptsOptions = null,
        private ?LocksOptions $locksOptions = null,
        private ?RoutingSettingsProvider $settings = null,
        private ?AccountSpendWindowReader $spendReader = null,
        private ?CallScopeRepository $callScopes = null,
        private ?ProviderCodecs $codecs = null,
        private ?LoggerInterface $logger = null,
        private BudgetGuardPolicy $budgetPolicy = new BudgetGuardPolicy,
        private ?RetryEligibilityPolicy $retryPolicy = null,
    ) {}

    public function approvedReplay(RequestIdentity $identity): bool
    {
        $db = $this->db();
        $requestsTable = SchemaTables::table('provider_requests', $db);

        return ProviderRow::one(
            "SELECT logical_request_id FROM {$requestsTable} WHERE logical_key=decode(?,'hex')
             AND replay_of IS NOT NULL AND command_id IS NOT NULL AND replay_actor IS NOT NULL AND replay_reason IS NOT NULL",
            [$identity->logicalKey],
            $db,
        ) !== null;
    }

    public function authorize(
        ProviderOperationPlan $plan,
        string $attempt,
        int $generation,
        string $periodId,
        ?ProviderOperationIds $ids = null,
        ?ProviderWireRequest $wire = null,
        ?string $spendScopeKey = null,
    ): AuthorizedProviderOperation {
        $db = $this->db();
        TransactionGuard::requireActive('Financial operation', $db);
        $wire?->assertOperation($plan);
        $ids ??= ProviderOperationIds::allocate();
        if (! Str::isUuid($attempt) || $generation < 1) {
            throw new InvalidArgumentException('Invalid opaque operation owner.');
        }

        $effectiveScopeKey = $spendScopeKey ?? $plan->spendScopeKey;
        if ($effectiveScopeKey !== null && trim($effectiveScopeKey) === '') {
            throw new InvalidArgumentException('Spend scope key must be non-empty when provided.');
        }

        $locks = $this->locksOptions ?? $this->options->locks;
        $receipts = $this->receiptsOptions ?? $this->options->receipts;

        // Canonical lock order: advisory locks (global_budget -> spend scope) BEFORE row locks.
        $db->selectOne('SELECT pg_advisory_xact_lock(hashtext(?))', [$locks->prefix.':global_budget']);
        if ($effectiveScopeKey !== null) {
            $db->selectOne('SELECT pg_advisory_xact_lock(hashtext(?))', [$locks->prefix.':scope:'.$effectiveScopeKey]);
        }

        $account = $this->finance->lockAccount($plan->context->account, $plan->pricing->currency);
        $period = $this->finance->lockPeriod($periodId, $plan->context->account, $plan->pricing->currency, $plan->pricing->validUntil);
        if (! $period->bool('current') || ! $period->bool('pricing_current')) {
            throw new OperationDenied('pricing_or_period_expired');
        }

        $now = DatabaseClock::now($db);
        $catalogAccount = $this->lockCatalogAccountForContext($plan->context);
        if ($catalogAccount !== null) {
            $this->assertCatalogAccountEligibleLocked($catalogAccount, $now);
        }

        $requestsTable = SchemaTables::table('provider_requests', $db);
        $callsTable = SchemaTables::table('provider_calls', $db);
        $providersTable = SchemaTables::table('providers', $db);
        $reservationsTable = SchemaTables::table('budget_reservations', $db);
        $periodsTable = SchemaTables::table('budget_periods', $db);
        $accountsTable = SchemaTables::table('accounts', $db);

        $requestId = $this->prepareLocked($plan, $ids->logicalRequestId);
        $request = ProviderRow::one(
            "SELECT state,request_epoch,max_physical_attempts,context_json::text AS context_json FROM {$requestsTable} WHERE logical_request_id=? FOR UPDATE",
            [$requestId],
            $db,
        ) ?? throw new LogicException('Missing prepared request.');

        if ($request->int('max_physical_attempts') !== $plan->maxPhysicalAttempts) {
            throw new OperationDenied('physical_budget_policy_drift');
        }
        if ($request->string('context_json') !== $plan->context->json
            && PinnedLlmContext::restore($request->string('context_json'))->json !== $plan->context->json) {
            throw new OperationDenied('pinned_context_conflict');
        }

        // Duplicate authorize is not a new reserve. It can only return the same unclaimed owner.
        $prior = ProviderRow::one(
            "SELECT physical_call_id,owner_attempt_id,owner_work_generation FROM {$callsTable} WHERE logical_request_id=? ORDER BY ordinal DESC LIMIT 1",
            [$requestId],
            $db,
        );
        if ($request->string('state') === 'sending' && $prior !== null && $prior->string('owner_attempt_id') === $attempt && $prior->int('owner_work_generation') === $generation) {
            $call = $this->get($prior->string('physical_call_id'));
            if ($call->wireFingerprint !== $wire?->fingerprint) {
                throw new OperationDenied('sealed_wire_conflict');
            }
            if ($call->claimed) {
                throw new OperationDenied('already_claimed');
            }

            return $call->authorization;
        }

        $ordinal = $this->assertRetryEligibleLocked($request, $requestId, $prior, $plan, $wire);

        $effectiveBillingMode = $plan->context->billingMode
            ?? (is_string($plan->context->options['billing_mode'] ?? null) ? $plan->context->options['billing_mode'] : null)
            ?? $catalogAccount?->billing_mode;
        if ($effectiveBillingMode === 'subscription_quota' && self::hasNonZeroMonetaryPricing($plan->pricing)) {
            throw new OperationDenied('subscription_quota_monetary_charge_prohibited');
        }

        $this->finance->assertSendEligible($account, $plan->pricing->upperBound);
        if (bccomp($plan->pricing->upperBound, $period->decimal('available'), 8) > 0) {
            throw new OperationDenied('provider_budget');
        }

        $budgetSettings = $this->budgetPolicy->resolve($this->settings);
        $fxRate = UsdCurrencyConverter::formatRate($budgetSettings['usd_to_rub_rate']);
        $upperBoundNative = FinancialAmount::normalize($plan->pricing->upperBound);
        $upperBoundUsdMicros = 0;
        /** @var numeric-string $upperMicrosStr */
        $upperMicrosStr = '0';
        if (bccomp($upperBoundNative, '0', 8) > 0) {
            $convertedUpperMicros = UsdCurrencyConverter::toUsdMicros(
                $upperBoundNative,
                $plan->pricing->currency,
                $fxRate ?? '',
                ceil: true,
            );
            if ($convertedUpperMicros === null) {
                if ($catalogAccount !== null) {
                    throw new OperationDenied('unsupported_currency_conversion');
                }
            } else {
                if (bccomp($convertedUpperMicros, (string) PHP_INT_MAX, 0) > 0) {
                    throw new OperationDenied('provider_budget');
                }
                $upperMicrosStr = $convertedUpperMicros;
                $upperBoundUsdMicros = (int) $convertedUpperMicros;
            }
        }

        if ($catalogAccount !== null && $catalogAccount->billing_mode === 'metered_api' && $upperBoundUsdMicros > 0) {
            $spendReader = $this->spendReader ?? new AccountSpendWindowReader($this->options, $this->settings, $this->budgetPolicy);

            try {
                $maxPerScopeMicros = (string) CostMath::usdStringToMicros(FinancialAmount::normalize($budgetSettings['max_cost_per_scope_usd']));
                $scopeSpentMicros = $effectiveScopeKey !== null
                    ? $spendReader->scopeSpentMicros($effectiveScopeKey)
                    : '0';
                if (bccomp(bcadd($scopeSpentMicros, $upperMicrosStr, 0), $maxPerScopeMicros, 0) > 0) {
                    throw new OperationDenied('max_cost_per_document_exceeded');
                }

                $remainingMicros = $spendReader->accountRemainingMicros($catalogAccount);
                if ($remainingMicros !== null && bccomp($remainingMicros, $upperMicrosStr, 0) < 0) {
                    throw new OperationDenied('provider_budget');
                }

                if ($catalogAccount->daily_budget_micros !== null) {
                    $dailySpent = $spendReader->accountDailySpentMicros($catalogAccount, $now);
                    if (bccomp(bcadd($dailySpent, $upperMicrosStr, 0), (string) $catalogAccount->daily_budget_micros, 0) > 0) {
                        throw new OperationDenied('provider_budget');
                    }
                }

                $globalCapMicros = (string) CostMath::usdStringToMicros(FinancialAmount::normalize($budgetSettings['global_daily_spend_cap_usd']));
                $globalDaily = $spendReader->globalDailySpentMicros($now);
                if (bccomp(bcadd($globalDaily, $upperMicrosStr, 0), $globalCapMicros, 0) > 0) {
                    throw new OperationDenied('provider_budget');
                }

                if ($catalogAccount->ten_min_spend_guard_micros !== null) {
                    $tenMinSpent = $spendReader->accountTenMinSpentMicros($catalogAccount, $now);
                    if (bccomp(bcadd($tenMinSpent, $upperMicrosStr, 0), (string) $catalogAccount->ten_min_spend_guard_micros, 0) > 0) {
                        throw new OperationDenied('provider_budget');
                    }
                }
            } catch (CurrencyConversionUnavailableException) {
                throw new OperationDenied('unsupported_currency_conversion');
            }
        }

        $provider = ProviderRow::one("SELECT id FROM {$providersTable} WHERE code=? AND is_active=true", [$plan->context->provider], $db)
            ?? throw new OperationDenied('provider_configuration_hold');
        $physical = $ids->physicalCallId;
        $reservation = $ids->reservationId;
        $token = $ids->authorizationToken;
        $epoch = $request->int('request_epoch') + ($ordinal > 1 ? 1 : 0);

        $db->insert(
            "INSERT INTO {$callsTable}(physical_call_id,logical_request_id,ordinal,provider_id,account_id,api_surface,model,request_epoch,
             owner_attempt_id,owner_work_generation,send_authorization_token,usage_status,cost_estimate,receipt_id,receipt_state,receipt_upload_key,receipt_disk,reservation_id,wire_fingerprint)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,'unknown',?,?,'pending',?,?,?,decode(?,'hex'))",
            [
                $physical,
                $requestId,
                $ordinal,
                $provider->int('id'),
                $plan->context->account,
                $plan->context->apiVersion,
                $plan->context->model,
                $epoch,
                $attempt,
                $generation,
                $token,
                $plan->pricing->upperBound,
                $ids->receiptId,
                ReceiptStore::uploadKeyFor($physical, options: $receipts),
                ReceiptStore::resolveDisk($receipts),
                $reservation,
                $wire?->fingerprint,
            ],
        );

        $storedPricingSnapshotJson = self::encodeStoredPricingSnapshot(
            snapshot: $plan->pricing,
            catalogAccountId: $catalogAccount?->id,
            reservedUsdMicros: $catalogAccount !== null && $effectiveBillingMode !== 'subscription_quota' ? $upperBoundUsdMicros : null,
            fxRate: strtoupper($plan->pricing->currency) === 'RUB' ? $fxRate : null,
        );

        $db->insert(
            "INSERT INTO {$reservationsTable}(id,operation_id,period_id,upper_bound,state,pricing_snapshot,pricing_snapshot_schema_version)
             VALUES (?,?,?,?,'reserved',?::jsonb,?)",
            [$reservation, $physical, $periodId, $plan->pricing->upperBound, $storedPricingSnapshotJson, $plan->pricing->schemaVersion],
        );
        $db->update("UPDATE {$periodsTable} SET reserved=reserved+? WHERE id=?", [$plan->pricing->upperBound, $periodId]);
        if ($catalogAccount !== null && $effectiveBillingMode !== 'subscription_quota' && $upperBoundUsdMicros > 0) {
            $db->update(
                "UPDATE {$accountsTable} SET ledger_reserved_micros = ledger_reserved_micros + ?, updated_at = clock_timestamp() WHERE id = ?",
                [$upperBoundUsdMicros, $catalogAccount->id],
            );
        }

        if ($effectiveScopeKey !== null) {
            ($this->callScopes ?? new CallScopeRepository($this->options))->recordScopeLocked($physical, $effectiveScopeKey);
        }

        $db->update("UPDATE {$requestsTable} SET state='sending',request_epoch=?,reservation_amount=? WHERE logical_request_id=?", [$epoch, $plan->pricing->upperBound, $requestId]);

        return new AuthorizedProviderOperation($requestId, $physical, $epoch, $token, $attempt, $generation, $reservation);
    }

    public function get(string $physical): ProviderCall
    {
        $db = $this->db();
        $callsTable = SchemaTables::table('provider_calls', $db);
        $requestsTable = SchemaTables::table('provider_requests', $db);
        $reservationsTable = SchemaTables::table('budget_reservations', $db);
        $periodsTable = SchemaTables::table('budget_periods', $db);

        $row = ProviderRow::one(
            "SELECT c.*,encode(c.wire_fingerprint,'hex') AS wire_hex,q.purpose,q.state,encode(q.recipe_hash,'hex') AS recipe_hex,encode(q.input_hash,'hex') AS input_hex,
             q.context_json::text AS context_json,p.currency,r.period_id,r.upper_bound,r.pricing_snapshot->>'catalog_account_id' AS snapshot_catalog_account_id,encode(c.receipt_hash,'hex') AS receipt_hex
             FROM {$callsTable} c JOIN {$requestsTable} q ON q.logical_request_id=c.logical_request_id
             JOIN {$reservationsTable} r ON r.id=c.reservation_id JOIN {$periodsTable} p ON p.id=r.period_id WHERE c.physical_call_id=?",
            [$physical],
            $db,
        ) ?? throw new OperationDenied('physical_call_missing');

        $context = PinnedLlmContext::restore($row->string('context_json'));
        $snapshotCatalogAccountId = $row->nullableString('snapshot_catalog_account_id');

        return new ProviderCall(
            authorization: new AuthorizedProviderOperation(
                logicalRequestId: $row->string('logical_request_id'),
                physicalCallId: $physical,
                requestEpoch: $row->int('request_epoch'),
                sendAuthorizationToken: $row->string('send_authorization_token'),
                ownerAttemptId: $row->string('owner_attempt_id'),
                ownerWorkGeneration: $row->int('owner_work_generation'),
                reservationId: $row->string('reservation_id'),
            ),
            purpose: OperationPurpose::from($row->string('purpose')),
            recipeHash: $row->string('recipe_hex'),
            inputHash: $row->string('input_hex'),
            context: $context,
            currency: $row->string('currency'),
            periodId: $row->string('period_id'),
            upperBound: $row->decimal('upper_bound'),
            requestState: $row->string('state'),
            claimed: $row->nullableString('send_claimed_at') !== null,
            receiptId: $row->string('receipt_id'),
            receiptDisk: $row->string('receipt_disk'),
            receiptUploadKey: $row->string('receipt_upload_key'),
            receiptHash: $row->nullableString('receipt_hex'),
            outcome: $row->nullableString('outcome'),
            recordedAssessment: $row->nullableString('receipt_hex') === null ? null : new ReceiptAssessment(
                outcome: ReceiptOutcome::from($row->string('outcome')),
                cost: $row->nullableString('cost_actual'),
                policyEvidence: $row->string('charge_evidence'),
                usage: ($usage = $row->nullableString('usage')) === null ? null : ProviderUsage::restore($usage),
                resolvedModelVersion: $row->nullableString('resolved_model_version'),
                finishReason: $row->nullableString('finish_reason'),
            ),
            wireFingerprint: $row->nullableString('wire_hex'),
            catalogAccountId: $context->catalogAccountId ?? ($snapshotCatalogAccountId !== null && Str::isUuid($snapshotCatalogAccountId) ? $snapshotCatalogAccountId : null),
        );
    }

    /** @param-out ProviderRow $lockedAccount */
    public function lock(
        ProviderCall $expected,
        ?ProviderRow &$lockedAccount = null,
        ?LlmAccount &$lockedCatalogAccount = null,
        bool $lockCatalogAccount = false,
    ): ProviderCall {
        $db = $this->db();
        $requestsTable = SchemaTables::table('provider_requests', $db);
        $callsTable = SchemaTables::table('provider_calls', $db);

        $lockedAccount = $this->finance->lockAccount($expected->context->account, $expected->currency);
        $this->finance->lockPeriod($expected->periodId, $expected->context->account, $expected->currency);
        $lockedCatalogAccount = $lockCatalogAccount ? $this->lockCatalogAccountForContext($expected->context, $expected->catalogAccountId) : null;
        ProviderRow::one("SELECT logical_request_id FROM {$requestsTable} WHERE logical_request_id=? FOR UPDATE", [$expected->authorization->logicalRequestId], $db);
        ProviderRow::one("SELECT physical_call_id FROM {$callsTable} WHERE physical_call_id=? FOR UPDATE", [$expected->authorization->physicalCallId], $db);
        $current = $this->get($expected->authorization->physicalCallId);
        if (! $current->authorization->sameAuthorityAs($expected->authorization)
            || $current->recipeHash !== $expected->recipeHash
            || $current->inputHash !== $expected->inputHash) {
            throw new OperationDenied('operation_identity_drift');
        }

        return $current;
    }

    /** Financial half of joint-send; caller owns the full consumer prefix and network atomicity. */
    public function claimFinancialLocked(AuthorizedProviderOperation $authorization, ?string $wireFingerprint = null): bool
    {
        $db = $this->db();
        $reservationsTable = SchemaTables::table('budget_reservations', $db);
        $callsTable = SchemaTables::table('provider_calls', $db);
        $requestsTable = SchemaTables::table('provider_requests', $db);

        $account = null;
        $catalogAccount = null;
        $call = $this->lock($this->get($authorization->physicalCallId), $account, $catalogAccount, lockCatalogAccount: true);
        if (! $call->authorization->sameAuthorityAs($authorization)
            || $call->claimed
            || $call->requestState !== 'sending'
            || $call->outcome === 'not_sent'
            || $call->wireFingerprint !== $wireFingerprint) {
            return false;
        }
        $reservation = ProviderRow::one(
            "SELECT state,(pricing_snapshot->>'valid_until')::timestamptz > clock_timestamp() AS pricing_current
             FROM {$reservationsTable} WHERE id=? FOR UPDATE",
            [$call->authorization->reservationId],
            $db,
        );
        if ($reservation === null || $reservation->string('state') !== 'reserved' || ! $reservation->bool('pricing_current')) {
            throw new OperationDenied('pricing_or_reservation_expired');
        }
        $this->finance->assertSendEligible($account, $call->upperBound, alreadyReserved: true);
        if ($catalogAccount !== null) {
            $this->assertCatalogAccountEligibleLocked($catalogAccount, DatabaseClock::now($db));
        }

        return $db->update(
            "UPDATE {$callsTable} c SET send_claimed_at=clock_timestamp()
             FROM {$requestsTable} q WHERE c.physical_call_id=? AND c.send_authorization_token=? AND c.request_epoch=?
             AND c.send_claimed_at IS NULL AND c.receipt_state='pending' AND q.logical_request_id=c.logical_request_id AND q.state='sending' AND q.request_epoch=c.request_epoch",
            [$authorization->physicalCallId, $authorization->sendAuthorizationToken, $authorization->requestEpoch],
        ) === 1;
    }

    public function interruptLocked(ProviderCall $expected, bool $provedNotSent = false, ?ProviderTransportOutcome $transport = null): void
    {
        $db = $this->db();
        $requestsTable = SchemaTables::table('provider_requests', $db);
        $callsTable = SchemaTables::table('provider_calls', $db);

        $call = $this->lock($expected);
        $currentEpoch = ProviderRow::one(
            "SELECT request_epoch FROM {$requestsTable} WHERE logical_request_id=?",
            [$call->authorization->logicalRequestId],
            $db,
        )?->int('request_epoch');
        if ($currentEpoch !== $call->authorization->requestEpoch) {
            return;
        }

        $callStatus = ProviderRow::one(
            "SELECT sent_at, outcome FROM {$callsTable} WHERE physical_call_id=?",
            [$call->authorization->physicalCallId],
            $db,
        );
        if ($callStatus === null || $callStatus->nullableString('sent_at') !== null || $callStatus->nullableString('outcome') !== null) {
            return;
        }

        if (! in_array($call->requestState, ['sending', 'unknown'], true) || $call->receiptHash !== null) {
            return;
        }

        if ($transport !== null && $transport->physicalCallId === $call->authorization->physicalCallId && $transport->failure !== null) {
            $facts = ProviderFailureFacts::facts($transport);
            $db->update("UPDATE {$callsTable} SET failure_code=?, timeout_phase=? WHERE physical_call_id=?",
                [$transport->failure->value, $facts['timeout_phase'] ?? null, $transport->physicalCallId]);
        }
        if (! $call->claimed || $provedNotSent) {
            $this->finance->settleLocked($call, '0');
            $receiptState = $call->claimed ? 'pre_send_not_sent' : 'not_sent';
            $evidence = $call->claimed ? 'pre_send_failure_proved_not_sent' : 'unclaimed_authorization_revoked';
            $db->update(
                "UPDATE {$callsTable} SET receipt_state=?,outcome='not_sent',cost_actual=0,usage_status='known',charge_evidence=? WHERE physical_call_id=?",
                [$receiptState, $evidence, $call->authorization->physicalCallId],
            );
            $db->update(
                "UPDATE {$requestsTable} SET state='failed_known',request_epoch=request_epoch+1 WHERE logical_request_id=?",
                [$call->authorization->logicalRequestId],
            );
        } else {
            $db->update("UPDATE {$callsTable} SET receipt_state='unknown',outcome='unknown' WHERE physical_call_id=?", [$call->authorization->physicalCallId]);
            $db->update("UPDATE {$requestsTable} SET state='unknown' WHERE logical_request_id=?", [$call->authorization->logicalRequestId]);
        }
    }

    public function acceptReceiptLocked(VerifiedReceipt $receipt): void
    {
        $db = $this->db();
        $callsTable = SchemaTables::table('provider_calls', $db);
        $requestsTable = SchemaTables::table('provider_requests', $db);

        $call = $this->lock($receipt->call);
        if (! $call->claimed || $call->outcome === 'not_sent') {
            throw new OperationDenied('receipt_without_send_claim');
        }
        if ($call->receiptHash !== null) {
            if ($call->receiptHash !== $receipt->hash) {
                throw new OperationDenied('immutable_receipt_conflict');
            }

            return;
        }
        $assessment = $receipt->assessment;
        $unknown = $assessment->outcome === ReceiptOutcome::Unknown;
        if (! $unknown && $assessment->resolvedModelVersion !== null) {
            self::assertReportedModelMatchesPinned(
                provider: $call->context->provider,
                pinnedModel: $call->context->model,
                reportedModel: $assessment->resolvedModelVersion,
            );
        }
        $usage = $assessment->usage;
        $amount = $unknown ? null : ($assessment->cost ?? ($usage === null || $usage->unknown
            ? $call->upperBound : $this->actualCost(call: $call, usage: $usage)));
        $isSubscription = $call->context->billingMode === 'subscription_quota'
            || ($call->context->options['billing_mode'] ?? null) === 'subscription_quota';
        if ($isSubscription && $amount !== null && bccomp(FinancialAmount::normalize($amount), '0', 8) > 0) {
            throw new OperationDenied('subscription_quota_monetary_charge_prohibited');
        }
        if ($amount !== null) {
            $this->finance->settleLocked($call, $amount, $receipt->hash);
        }
        $usageJson = $assessment->usage?->json();
        $usageSchemaVersion = ProviderUsage::schemaVersionForJson($usageJson);

        $db->update(
            "UPDATE {$callsTable} SET receipt_state='verified',receipt_key=receipt_upload_key,receipt_hash=decode(?,'hex'),receipt_schema_version=1,
             http_status=?,response_at=clock_timestamp(),outcome=?,charge_evidence=?,cost_actual=?,usage_status=?,usage=?::jsonb,usage_schema_version=?,
             resolved_model_version=?,finish_reason=?, failure_code=? WHERE physical_call_id=?",
            [
                $receipt->hash,
                $receipt->status,
                $assessment->outcome->value,
                $assessment->policyEvidence,
                $amount,
                $unknown || ($assessment->usage->unknown ?? true) ? 'unknown' : 'known',
                $usageJson,
                $usageSchemaVersion,
                $assessment->resolvedModelVersion,
                $assessment->finishReason,
                $receipt->status >= 400 ? ProviderFailureFacts::http($receipt->status, $receipt->body)['failure_code'] : null,
                $call->authorization->physicalCallId,
            ],
        );

        if ($call->requestState !== 'abandoned_unknown') {
            $state = match ($assessment->outcome) {
                ReceiptOutcome::Success => 'completed',
                ReceiptOutcome::NonbillableCacheMiss, ReceiptOutcome::NonbillableRetry, ReceiptOutcome::BilledError => 'failed_known',
                ReceiptOutcome::Unknown => 'unknown',
            };
            $db->update("UPDATE {$requestsTable} SET state=? WHERE logical_request_id=?", [$state, $call->authorization->logicalRequestId]);
        }
    }

    /** A command creates an audited durable replay intent, never releases the old obligation. */
    public function replay(ProviderCall $original, string $commandId, string $actor, string $reason): RequestIdentity
    {
        if (! Str::isUuid($commandId) || $actor === '' || $reason === '') {
            throw new InvalidArgumentException('Explicit replay approval required.');
        }

        $db = $this->db();
        $requestsTable = SchemaTables::table('provider_requests', $db);

        return $db->transaction(function () use ($db, $requestsTable, $original, $commandId, $actor, $reason): RequestIdentity {
            $call = $this->lock($original);
            $existing = ProviderRow::one(
                "SELECT *,encode(recipe_hash,'hex') AS recipe_hex,encode(input_hash,'hex') AS input_hex FROM {$requestsTable} WHERE command_id=?",
                [$commandId],
                $db,
            );
            if ($existing !== null) {
                if ($existing->string('replay_of') !== $call->authorization->logicalRequestId
                    || $existing->string('replay_actor') !== $actor
                    || $existing->string('replay_reason') !== $reason) {
                    throw new OperationDenied('replay_command_conflict');
                }

                return new RequestIdentity(
                    $existing->string('recipe_hex'),
                    $existing->string('input_hex'),
                    OperationPurpose::from($existing->string('purpose')),
                    $existing->int('semantic_reask_ordinal'),
                    $existing->string('replay_intent_id'),
                );
            }
            $hasResolvedReceipt = $call->receiptHash !== null
                && $call->recordedAssessment?->outcome !== ReceiptOutcome::Unknown;
            if ($hasResolvedReceipt || ! in_array($call->requestState, ['unknown', 'abandoned_unknown'], true)) {
                throw new OperationDenied('replay_requires_unresolved_missing_receipt');
            }
            $old = ProviderRow::one(
                "SELECT semantic_reask_ordinal,consumer_correlation_id,max_physical_attempts FROM {$requestsTable} WHERE logical_request_id=?",
                [$call->authorization->logicalRequestId],
                $db,
            ) ?? throw new LogicException('Missing replay source.');
            $identity = new RequestIdentity($call->recipeHash, $call->inputHash, $call->purpose, $old->int('semantic_reask_ordinal'), (string) Str::uuid());
            $db->insert(
                "INSERT INTO {$requestsTable}(logical_request_id,logical_key,recipe_hash,input_hash,purpose,semantic_reask_ordinal,replay_intent_id,replay_of,
                 command_id,replay_actor,replay_reason,state,request_epoch,consumer_correlation_id,context_json,context_schema_version,max_physical_attempts)
                 VALUES (?,decode(?,'hex'),decode(?,'hex'),decode(?,'hex'),?,?,?,?,?,?,?,'prepared',1,?,?::jsonb,1,?)",
                [
                    (string) Str::uuid(),
                    $identity->logicalKey,
                    $identity->recipeHash,
                    $identity->inputHash,
                    $identity->purpose->value,
                    $identity->semanticReaskOrdinal,
                    $identity->replayIntentId,
                    $call->authorization->logicalRequestId,
                    $commandId,
                    $actor,
                    $reason,
                    $old->string('consumer_correlation_id'),
                    $call->context->json,
                    $old->int('max_physical_attempts'),
                ],
            );

            return $identity;
        });
    }

    /** Abandon retains the unknown reserve; conservative settlement explicitly charges its full bound. */
    public function abandon(ProviderCall $expected, string $actor, string $reason, bool $conservativelySettle = false): void
    {
        if ($actor === '' || $reason === '') {
            throw new InvalidArgumentException('Audited financial action required.');
        }

        $db = $this->db();
        $requestsTable = SchemaTables::table('provider_requests', $db);
        $actionsTable = SchemaTables::table('financial_actions', $db);

        $db->transaction(function () use ($db, $requestsTable, $actionsTable, $expected, $actor, $reason, $conservativelySettle): void {
            $call = $this->lock($expected);
            if (! in_array($call->requestState, ['unknown', 'abandoned_unknown'], true)) {
                throw new OperationDenied('only_unknown_can_be_abandoned');
            }
            if ($conservativelySettle) {
                $this->finance->settleLocked($call, $call->upperBound);
            }
            $db->update("UPDATE {$requestsTable} SET state='abandoned_unknown' WHERE logical_request_id=?", [$call->authorization->logicalRequestId]);
            $db->insert(
                "INSERT INTO {$actionsTable}(id,account_id,currency,physical_call_id,action,actor,reason,details,details_schema_version)
                 VALUES (?,?,?,?,?,?,?,?::jsonb,1)",
                [
                    (string) Str::uuid(),
                    $call->context->account,
                    $call->currency,
                    $call->authorization->physicalCallId,
                    $conservativelySettle ? 'conservative_settlement' : 'abandon_unknown',
                    $actor,
                    $reason,
                    CanonicalJson::encode(['original_period_id' => $call->periodId, 'upper_bound' => $call->upperBound]),
                ],
            );
        });
    }

    /**
     * Releases stale `reserved` budget holds left behind by `unknown` / `abandoned_unknown` calls.
     *
     * @return array{matched: int, released: int, released_amount: string, call_ids: list<string>}
     */
    public function releaseStaleUnknownReservations(
        int $olderThanHours,
        string $actor,
        string $reason,
        ?string $accountId = null,
        bool $dryRun = false,
    ): array {
        if ($olderThanHours < 1) {
            throw new InvalidArgumentException('olderThanHours must be >= 1.');
        }
        if (trim($actor) === '' || trim($reason) === '') {
            throw new InvalidArgumentException('Audited actor and reason are required.');
        }

        $db = $this->db();
        $reservationsTable = SchemaTables::table('budget_reservations', $db);
        $callsTable = SchemaTables::table('provider_calls', $db);
        $requestsTable = SchemaTables::table('provider_requests', $db);
        $periodsTable = SchemaTables::table('budget_periods', $db);
        $actionsTable = SchemaTables::table('financial_actions', $db);

        $query = $db->table("{$reservationsTable} as b")
            ->join("{$callsTable} as c", 'c.reservation_id', '=', 'b.id')
            ->join("{$requestsTable} as r", 'r.logical_request_id', '=', 'c.logical_request_id')
            ->join("{$periodsTable} as p", 'p.id', '=', 'b.period_id')
            ->where('b.state', 'reserved')
            ->whereIn('r.state', ['unknown', 'abandoned_unknown'])
            ->whereRaw('coalesce(c.sent_at, c.send_claimed_at) < clock_timestamp() - make_interval(hours => ?)', [$olderThanHours])
            ->select(['c.physical_call_id', 'b.upper_bound']);

        if ($accountId !== null && trim($accountId) !== '') {
            $query->where('p.account_id', trim($accountId));
        }

        $callIds = [];
        $matchedAmount = '0.00000000';
        foreach ($query->orderBy('b.id')->get() as $row) {
            $callIds[] = is_string($row->physical_call_id ?? null) ? $row->physical_call_id : throw new LogicException('Malformed call id.');
            $matchedAmount = bcadd($matchedAmount, FinancialAmount::normalize(is_scalar($row->upper_bound ?? null) ? (string) $row->upper_bound : '0'), 8);
        }

        if ($dryRun || $callIds === []) {
            return ['matched' => count($callIds), 'released' => 0, 'released_amount' => $matchedAmount, 'call_ids' => $callIds];
        }

        $released = 0;
        $releasedAmount = '0.00000000';
        foreach ($callIds as $callId) {
            [$outcome, $call, $bound] = $db->transaction(
                /** @return array{StaleReservationRelease, ProviderCall, numeric-string|null} */
                function () use ($db, $requestsTable, $actionsTable, $callId, $actor, $reason): array {
                    $call = $this->lock($this->get($callId));
                    if (! in_array($call->requestState, ['unknown', 'abandoned_unknown'], true)) {
                        return [StaleReservationRelease::RequestResolved, $call, null];
                    }
                    $bound = $this->finance->releaseUnknownLocked($call);
                    if ($bound === null) {
                        return [StaleReservationRelease::ReservationClosed, $call, null];
                    }
                    $db->update(
                        "UPDATE {$requestsTable} SET state='abandoned_unknown' WHERE logical_request_id=? AND state='unknown'",
                        [$call->authorization->logicalRequestId],
                    );
                    $db->insert(
                        "INSERT INTO {$actionsTable}(id,account_id,currency,physical_call_id,action,actor,reason,details,details_schema_version)
                         VALUES (?,?,?,?,?,?,?,?::jsonb,1)",
                        [
                            (string) Str::uuid(),
                            $call->context->account,
                            $call->currency,
                            $callId,
                            'release_stale_unknown_reserve',
                            $actor,
                            $reason,
                            CanonicalJson::encode([
                                'reservation_id' => $call->authorization->reservationId,
                                'period_id' => $call->periodId,
                                'released_upper_bound' => $bound,
                            ]),
                        ],
                    );

                    return [StaleReservationRelease::Released, $call, $bound];
                },
            );

            $this->logger?->info('llm.reservation.stale_unknown_release', [
                'outcome' => $outcome->value,
                'physical_call_id' => $callId,
                'logical_request_id' => $call->authorization->logicalRequestId,
                'reservation_id' => $call->authorization->reservationId,
                'period_id' => $call->periodId,
                'budget_account' => $call->context->account,
                'released_upper_bound' => $bound,
                'currency' => $call->currency,
                'actor' => $actor,
            ]);
            if ($outcome === StaleReservationRelease::Released) {
                $released++;
                $releasedAmount = bcadd($releasedAmount, $bound, 8);
            }
        }

        return ['matched' => count($callIds), 'released' => $released, 'released_amount' => $releasedAmount, 'call_ids' => $callIds];
    }

    private function prepareLocked(ProviderOperationPlan $plan, string $id): string
    {
        $db = $this->db();
        $requestsTable = SchemaTables::table('provider_requests', $db);
        $identity = $plan->identity;

        $db->insert(
            "INSERT INTO {$requestsTable}(logical_request_id,logical_key,recipe_hash,input_hash,purpose,semantic_reask_ordinal,replay_intent_id,
             state,request_epoch,consumer_correlation_id,context_json,context_schema_version,max_physical_attempts)
             VALUES (?,decode(?,'hex'),decode(?,'hex'),decode(?,'hex'),?,?,?,'prepared',1,?,?::jsonb,1,?) ON CONFLICT(logical_key) DO NOTHING",
            [
                $id,
                $identity->logicalKey,
                $identity->recipeHash,
                $identity->inputHash,
                $identity->purpose->value,
                $identity->semanticReaskOrdinal,
                $identity->replayIntentId,
                $plan->consumerCorrelationId,
                $plan->context->json,
                $plan->maxPhysicalAttempts,
            ],
        );

        $row = ProviderRow::one(
            "SELECT logical_request_id,consumer_correlation_id FROM {$requestsTable} WHERE logical_key=decode(?,'hex')",
            [$identity->logicalKey],
            $db,
        ) ?? throw new LogicException('Missing request dedup authority.');
        if ($row->string('consumer_correlation_id') !== $plan->consumerCorrelationId) {
            throw new OperationDenied('consumer_correlation_conflict');
        }

        return $row->string('logical_request_id');
    }

    private function assertRetryEligibleLocked(
        ProviderRow $request,
        string $requestId,
        ?ProviderRow $prior,
        ProviderOperationPlan $plan,
        ?ProviderWireRequest $wire,
    ): int {
        if (! in_array($request->string('state'), ['prepared', 'failed_known'], true)) {
            throw new OperationDenied('request_not_retry_eligible');
        }

        $db = $this->db();
        $callsTable = SchemaTables::table('provider_calls', $db);
        $reservationsTable = SchemaTables::table('budget_reservations', $db);

        $history = ProviderRow::one(
            "SELECT COALESCE(max(c.ordinal), 0) AS last_ordinal,
                    count(*) FILTER (WHERE (
                        c.outcome = 'not_sent' AND c.receipt_state = 'not_sent'
                        AND c.charge_evidence = 'unclaimed_authorization_revoked'
                        AND c.send_claimed_at IS NULL AND c.sent_at IS NULL AND c.response_at IS NULL
                        AND c.http_status IS NULL AND c.receipt_hash IS NULL AND c.cost_actual = 0
                        AND r.operation_id = c.physical_call_id AND r.state = 'settled' AND r.settled_amount = 0
                    ) IS NOT TRUE) AS spent_attempts
             FROM {$callsTable} c
             LEFT JOIN {$reservationsTable} r ON r.id = c.reservation_id
             WHERE c.logical_request_id = ?",
            [$requestId],
            $db,
        ) ?? throw new LogicException('Missing provider attempt history aggregate.');

        $ordinal = $history->int('last_ordinal') + 1;
        if ($history->int('spent_attempts') >= $request->int('max_physical_attempts')) {
            throw new OperationDenied('physical_attempt_budget_exhausted');
        }
        if ($prior === null) {
            return $ordinal;
        }
        $previous = $this->get($prior->string('physical_call_id'));
        if ($previous->outcome !== 'not_sent') {
            $outcome = $previous->outcome !== null ? ReceiptOutcome::tryFrom($previous->outcome) : null;
            if ($outcome === null) {
                throw new OperationDenied('retry_charge_unproven');
            }

            $billingMode = $previous->context->billingMode
                ?? (is_string($previous->context->options['billing_mode'] ?? null)
                    ? $previous->context->options['billing_mode']
                    : 'unknown_unverified');
            $billingTier = $previous->context->billingTier
                ?? (is_string($previous->context->options['billing_tier'] ?? null)
                    ? $previous->context->options['billing_tier']
                    : 'unknown_unverified');

            $failureCode = ProviderRow::one(
                "SELECT failure_code FROM {$callsTable} WHERE physical_call_id=?",
                [$previous->authorization->physicalCallId],
                $db,
            )?->nullableString('failure_code');

            $decision = ($this->retryPolicy ?? new DefaultRetryEligibilityPolicy)->decide(new RetryCandidate(
                physicalCallId: $previous->authorization->physicalCallId,
                billingMode: $billingMode,
                billingTier: $billingTier,
                outcome: $outcome,
                costActual: $previous->recordedAssessment?->cost,
                failureCode: $failureCode,
            ));
            if (! $decision->allowed) {
                throw new OperationDenied($decision->reasonCode ?? 'retry_charge_unproven');
            }
        }

        $cacheMisses = ProviderRow::one(
            "SELECT count(*) AS count FROM {$callsTable} WHERE logical_request_id=? AND outcome='known_nonbillable_cache_miss'",
            [$requestId],
            $db,
        )?->int('count') ?? 0;

        if ($cacheMisses > 0 && $wire === null && $previous->wireFingerprint !== null) {
            throw new OperationDenied('cache_miss_requires_uncached_wire');
        }
        if ($cacheMisses > 0 && $wire !== null) {
            if ($plan->identity->purpose !== OperationPurpose::Generate || ! $this->isUncachedGenerationBody($plan->context->provider, $wire->body)) {
                throw new OperationDenied('cache_miss_requires_uncached_wire');
            }
            $afterMiss = ProviderRow::one(
                "SELECT count(*) AS count FROM {$callsTable} WHERE logical_request_id=? AND ordinal>
                 (SELECT min(ordinal) FROM {$callsTable} WHERE logical_request_id=? AND outcome='known_nonbillable_cache_miss')
                 AND send_claimed_at IS NOT NULL",
                [$requestId, $requestId],
                $db,
            )?->int('count') ?? 0;
            if ($afterMiss > 0) {
                throw new OperationDenied('uncached_retry_exhausted');
            }
        }
        if ($previous->outcome === ReceiptOutcome::NonbillableCacheMiss->value && $cacheMisses > 1) {
            throw new OperationDenied('uncached_retry_exhausted');
        }

        return $ordinal;
    }

    private function isUncachedGenerationBody(string $provider, string $body): bool
    {
        $codecs = $this->codecs ?? ProviderCodecs::default($this->options->wire);
        if ($codecs->has($provider)) {
            return $codecs->for($provider)->isUncachedGenerationBody($body);
        }

        $decoded = json_decode($body, associative: true, flags: JSON_THROW_ON_ERROR);

        return is_array($decoded) && ! array_key_exists('cachedContent', $decoded);
    }

    private function lockCatalogAccountForContext(PinnedLlmContext $context, ?string $resolvedCatalogAccountId = null): ?LlmAccount
    {
        $connName = $this->options->connection;

        $targetId = $resolvedCatalogAccountId ?? $context->catalogAccountId;
        if ($targetId !== null) {
            if (! Str::isUuid($targetId)) {
                throw new OperationDenied('provider_configuration_hold');
            }
            $groupId = LlmAccount::on($connName)->whereKey($targetId)->value('billing_group_id');
            $targetQuery = LlmAccount::on($connName)
                ->with(['provider', 'quotaSnapshots'])
                ->where(static function ($query) use ($targetId, $groupId): void {
                    if (is_string($groupId) && $groupId !== '') {
                        $query->where('billing_group_id', $groupId)->orWhereKey($targetId);
                    } else {
                        $query->whereKey($targetId);
                    }
                });
            $targetQuery->getQuery()->orderBy('id')->lockForUpdate();
            $locked = $targetQuery->get();

            /** @var LlmAccount|null $account */
            $account = $locked->firstWhere('id', $targetId);
            if ($account === null || $account->provider->driver !== $context->provider) {
                throw new OperationDenied('provider_configuration_hold');
            }
            if ($account->execution_via === 'direct_api' && $account->budget_account_id !== $context->account) {
                throw new OperationDenied('provider_configuration_hold');
            }

            return $account;
        }

        $remoteAccountId = $context->options['remote_account_id'] ?? null;
        $candidatesQuery = LlmAccount::on($connName)
            ->where('budget_account_id', $context->account)
            ->whereHas('provider', static function ($query) use ($context): void {
                $query->where('driver', $context->provider);
            })
            ->when(is_string($remoteAccountId) && $remoteAccountId !== '', static function ($query) use ($remoteAccountId): void {
                $query->where('remote_account_id', $remoteAccountId);
            });
        $candidatesQuery->getQuery()->orderBy('id');
        $candidateIds = $candidatesQuery->pluck('id')->all();

        if ($candidateIds === []) {
            return null;
        }
        if (count($candidateIds) > 1) {
            throw new OperationDenied('ambiguous_catalog_account');
        }

        $primaryId = $candidateIds[0];
        $groupId = LlmAccount::on($connName)->whereKey($primaryId)->value('billing_group_id');
        $lockQuery = LlmAccount::on($connName)
            ->with(['provider', 'quotaSnapshots'])
            ->where(static function ($query) use ($primaryId, $groupId): void {
                if (is_string($groupId) && $groupId !== '') {
                    $query->where('billing_group_id', $groupId)->orWhereKey($primaryId);
                } else {
                    $query->whereKey($primaryId);
                }
            });
        $lockQuery->getQuery()->orderBy('id')->lockForUpdate();
        $locked = $lockQuery->get();

        /** @var LlmAccount|null $account */
        $account = $locked->firstWhere('id', $primaryId);

        return $account;
    }

    private static function hasNonZeroMonetaryPricing(PricingSnapshot $pricing): bool
    {
        return bccomp(FinancialAmount::normalize($pricing->upperBound), '0', 8) > 0
            || $pricing->inputPerMillion > 0
            || $pricing->outputPerMillion > 0
            || $pricing->thinkingPerMillion > 0
            || $pricing->fixedCharge > 0
            || $pricing->cacheCreateCharge > 0
            || $pricing->storagePerTokenHour > 0
            || ($pricing->cachedInputPerMillion ?? 0) > 0
            || ($pricing->cacheWrite30mPerMillion ?? 0) > 0
            || ($pricing->cacheWrite12hPerMillion ?? 0) > 0;
    }

    /**
     * @param  numeric-string|null  $fxRate
     */
    private static function encodeStoredPricingSnapshot(
        PricingSnapshot $snapshot,
        ?string $catalogAccountId,
        ?int $reservedUsdMicros,
        ?string $fxRate,
    ): string {
        if ($catalogAccountId === null && $reservedUsdMicros === null && $fxRate === null) {
            return $snapshot->json;
        }

        $decoded = json_decode($snapshot->json, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($decoded)) {
            return $snapshot->json;
        }

        if ($catalogAccountId !== null) {
            $decoded['catalog_account_id'] = $catalogAccountId;
        }
        if ($reservedUsdMicros !== null) {
            $decoded['reserved_usd_micros'] = $reservedUsdMicros;
        }
        if ($fxRate !== null) {
            $decoded['usd_to_rub_rate'] = $fxRate;
        }

        return CanonicalJson::encode($decoded);
    }

    private function assertCatalogAccountEligibleLocked(LlmAccount $catalogAccount, CarbonImmutable $clock): void
    {
        if (! $catalogAccount->provider->is_active) {
            throw new OperationDenied('provider_configuration_hold');
        }
        if (! $catalogAccount->locally_enabled || ! $catalogAccount->is_available_remote) {
            throw new OperationDenied('paused');
        }
        if ($catalogAccount->status !== 'active') {
            throw new OperationDenied(match ($catalogAccount->status) {
                'balance_exhausted' => 'account_balance_exhausted',
                'spend_limit_exceeded' => 'account_spend_limit_exceeded',
                default => 'paused',
            });
        }
        if ($catalogAccount->cooldown_until !== null && $catalogAccount->cooldown_until->gt($clock)) {
            $retryAfter = max(1, $catalogAccount->cooldown_until->getTimestamp() - $clock->getTimestamp());

            throw new OperationDenied('account_cooldown', retryAfterSeconds: $retryAfter);
        }
        if ($catalogAccount->billing_group_id !== null && $catalogAccount->billing_group_id !== '') {
            $budgetSettings = $this->budgetPolicy->resolve($this->settings);
            if ($budgetSettings['gemini_prepay_auto_pause_on_402']) {
                $groupHeldQuery = LlmAccount::on($this->options->connection)
                    ->where('billing_group_id', $catalogAccount->billing_group_id)
                    ->where('status', 'balance_exhausted');
                $groupHeldQuery->getQuery()
                    ->whereIn('status_reason', [GeminiAssetReceiptPolicy::PREPAY_402_CODE, 'balance_exhausted_guard'])
                    ->whereRaw("COALESCE(billing_sync_config->'holds'->'balance_hold'->>'scope', '') <> 'single_account'");
                $groupHeld = $groupHeldQuery->getQuery()->exists();
                if ($groupHeld) {
                    throw new OperationDenied('billing_group_balance_exhausted');
                }
            }
        }
    }

    private function actualCost(ProviderCall $call, ProviderUsage $usage): string
    {
        $db = $this->db();
        $reservationsTable = SchemaTables::table('budget_reservations', $db);
        $row = ProviderRow::one(
            sql: "SELECT pricing_snapshot::text AS pricing_snapshot FROM {$reservationsTable} WHERE id=? AND operation_id=? AND period_id=?",
            bindings: [$call->authorization->reservationId, $call->authorization->physicalCallId, $call->periodId],
            connection: $db,
        ) ?? throw new OperationDenied('reservation_identity_mismatch');

        return PricingSnapshot::restore($row->string('pricing_snapshot'))->calculateActualCost($usage);
    }

    private static function assertReportedModelMatchesPinned(string $provider, string $pinnedModel, string $reportedModel): void
    {
        $stripModelsPrefix = static fn (string $model): string => str_starts_with($model, 'models/')
            ? substr($model, 7)
            : $model;

        $normalizedPinned = $stripModelsPrefix($pinnedModel);
        $normalizedReported = $stripModelsPrefix($reportedModel);

        if (LlmModel::isBannedModelKey($normalizedReported) || LlmModel::isBannedModelKey($reportedModel)) {
            throw new OperationDenied('reported_model_mismatch');
        }

        if (! in_array($provider, ['gemini', 'openai'], true)) {
            return;
        }

        if ($normalizedReported === $normalizedPinned) {
            return;
        }

        if ($provider === 'openai'
            && preg_match('/^'.preg_quote($normalizedPinned, '/').'-\d{4}-\d{2}-\d{2}$/D', $normalizedReported) === 1) {
            return;
        }

        throw new OperationDenied('reported_model_mismatch');
    }

    private function db(): Connection
    {
        return DB::connection($this->options->connection);
    }
}
