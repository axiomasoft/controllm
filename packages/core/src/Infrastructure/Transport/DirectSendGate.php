<?php

declare(strict_types=1);

namespace ControLlm\Infrastructure\Transport;

use ControLlm\Application\Execution\ProviderTransportOutcome;
use ControLlm\Application\Execution\ProviderWireRequest;
use ControLlm\Application\Execution\SendClaimResult;
use ControLlm\Application\Providers\ProviderDriverRegistry;
use ControLlm\Configuration\ControLlmOptions;
use ControLlm\Contracts\Security\CredentialResolver;
use ControLlm\Contracts\Transport\ProviderSendGate;
use ControLlm\Domain\Dto\Requests\AuthorizedProviderOperation;
use ControLlm\Domain\Enums\ProviderSendDenial;
use ControLlm\Errors\OperationDenied;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use ControLlm\Infrastructure\Repositories\Request\RequestRepository;
use ControLlm\Infrastructure\Time\Monotonic;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Override;
use Packman\Attributes\Api;

/**
 * Direct transaction-backed send gate claiming financial reservation before granting single-use HTTP transport.
 */
#[Api(since: '1.0')]
final readonly class DirectSendGate implements ProviderSendGate
{
    public function __construct(
        private RequestRepository $requests,
        private CredentialResolver $credentials,
        private DirectHttpTransport $http = new DirectHttpTransport,
        private ControLlmOptions $options = new ControLlmOptions,
        private int $dispatchWindowSeconds = 30,
        private ?ProviderDriverRegistry $drivers = null,
    ) {}

    #[Override]
    public function claimSend(AuthorizedProviderOperation $operation, ProviderWireRequest $wire): SendClaimResult
    {
        try {
            $claimedResult = $this->db()->transaction(function () use ($operation, $wire): ?DirectPreparedTransport {
                $call = $this->requests->get($operation->physicalCallId);
                if ($call->inputHash !== $wire->operation->identity->inputHash
                    || $call->recipeHash !== $wire->operation->identity->recipeHash) {
                    throw new OperationDenied('wire_mismatch');
                }

                if (! $this->requests->claimFinancialLocked($operation, $wire->fingerprint)) {
                    return null;
                }

                $credentialKey = $this->resolveCredentialKey($call->catalogAccountId, $call->context->provider);
                $apiKey = $this->credentials->resolve($credentialKey);
                if (! is_string($apiKey) || $apiKey === '') {
                    throw new OperationDenied('missing_provider_credential');
                }

                $windowNs = max(1, $this->dispatchWindowSeconds) * 1_000_000_000;
                $latestStartNs = Monotonic::nanoseconds() + $windowNs;

                return new DirectPreparedTransport(
                    http: $this->http,
                    expectedFingerprint: $wire->fingerprint,
                    physicalCallId: $operation->physicalCallId,
                    apiKey: $apiKey,
                    latestStartNs: $latestStartNs,
                    connection: $this->options->connection,
                );
            });
        } catch (OperationDenied $e) {
            return new SendClaimResult(null, self::mapDenial($e->getMessage()));
        }

        if ($claimedResult === null) {
            return new SendClaimResult(null, ProviderSendDenial::AlreadyClaimed);
        }

        return new SendClaimResult($claimedResult, null);
    }

    #[Override]
    public function recordTransportOutcome(string $physicalCallId, ProviderTransportOutcome $outcome): void
    {
        // Direct transport records receipt / interruption durability atomically inside RequestLedger/ProviderDispatch.
    }

    private function resolveCredentialKey(?string $catalogAccountId, string $provider): string
    {
        if ($catalogAccountId !== null) {
            $account = LlmAccount::on($this->options->connection)->find($catalogAccountId);
            if ($account !== null && is_string($account->credential_key) && $account->credential_key !== '') {
                return $account->credential_key;
            }
        }

        return $this->drivers?->findExternalDriver($provider)?->defaultCredentialKey() ?? $provider;
    }

    private static function mapDenial(string $code): ProviderSendDenial
    {
        return match ($code) {
            'already_claimed' => ProviderSendDenial::AlreadyClaimed,
            'pricing_or_reservation_expired', 'provider_budget', 'account_budget', 'financial_hold', 'account_policy_missing', 'budget_period_missing' => ProviderSendDenial::Financial,
            'account_cooldown', 'target_cooldown' => ProviderSendDenial::TargetCooldown,
            'account_paused', 'paused', 'billing_group_balance_exhausted', 'account_balance_exhausted', 'account_spend_limit_exceeded' => ProviderSendDenial::Paused,
            'rate_limit', 'rpm_limit', 'tpm_limit' => ProviderSendDenial::RateLimit,
            'capacity_wait', 'concurrency_limit' => ProviderSendDenial::CapacityWait,
            'sealed_wire_conflict', 'wire_fingerprint_mismatch', 'wire_mismatch' => ProviderSendDenial::WireMismatch,
            'operation_identity_drift', 'authorization_revoked', 'financial_reservation_not_active', 'consumer_operation_drift', 'physical_call_missing' => ProviderSendDenial::Revoked,
            'account_unknown_hold', 'account_exposure_hold' => ProviderSendDenial::PolicyReview,
            'missing_provider_credential', 'proxyma_claim_authorizer_missing', 'provider_configuration_hold', 'account_auth_expired', 'account_disabled', 'account_retired', 'account_missing' => ProviderSendDenial::Configuration,
            default => ProviderSendDenial::PolicyReview,
        };
    }

    private function db(): Connection
    {
        return DB::connection($this->options->connection);
    }
}
