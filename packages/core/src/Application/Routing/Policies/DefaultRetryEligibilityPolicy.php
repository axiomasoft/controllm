<?php

declare(strict_types=1);

namespace ControLlm\Application\Routing\Policies;

use ControLlm\Contracts\Execution\RetryEligibilityPolicy;
use ControLlm\Domain\Dto\Requests\FinancialAmount;
use ControLlm\Domain\Dto\Routing\RetryCandidate;
use ControLlm\Domain\Dto\Routing\RetryDecision;
use ControLlm\Domain\Enums\ReceiptOutcome;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use Override;
use Packman\Attributes\Api;

/**
 * Default retry eligibility policy allowing non-billable retries and proven zero-cost
 * subscription-quota retries while failing closed on metered errors without proven zero charge.
 */
#[Api(since: '1.0')]
final readonly class DefaultRetryEligibilityPolicy implements RetryEligibilityPolicy
{
    #[Override]
    public function decide(RetryCandidate $candidate): RetryDecision
    {
        if (in_array($candidate->outcome, [ReceiptOutcome::NonbillableRetry, ReceiptOutcome::NonbillableCacheMiss], true)) {
            return RetryDecision::allow();
        }

        if ($candidate->outcome !== ReceiptOutcome::BilledError) {
            return RetryDecision::deny('retry_charge_unproven');
        }

        if ($candidate->billingTier === LlmAccount::BANNED_BILLING_TIER || $candidate->billingTier === 'unknown_unverified') {
            return RetryDecision::deny('banned_billing_tier');
        }

        if ($candidate->billingMode !== 'subscription_quota') {
            return RetryDecision::deny('retry_charge_unproven');
        }

        if (! LlmAccount::isVerifiedTierForMode('subscription_quota', $candidate->billingTier)) {
            return RetryDecision::deny('retry_charge_unproven');
        }

        if ($candidate->costActual === null || bccomp(FinancialAmount::normalize($candidate->costActual), '0', 8) !== 0) {
            return RetryDecision::deny('retry_charge_unproven');
        }

        return RetryDecision::allow();
    }
}
