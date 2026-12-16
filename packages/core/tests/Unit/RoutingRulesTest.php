<?php

declare(strict_types=1);

namespace ControLlm\Core\Tests\Unit;

use ControLlm\Application\Routing\Policies\CompositeRetryEligibilityPolicy;
use ControLlm\Application\Routing\Policies\DefaultRetryEligibilityPolicy;
use ControLlm\Application\Routing\RoutingRulePipeline;
use ControLlm\Application\Routing\Rules\ActiveAvailabilityRule;
use ControLlm\Application\Routing\Rules\BillingTierGuardRule;
use ControLlm\Application\Routing\Rules\ContextWindowRule;
use ControLlm\Application\Routing\Rules\PaidApiFallbackRule;
use ControLlm\Application\Routing\Rules\ProviderPromptLimitRule;
use ControLlm\Application\Routing\SpendScopeLockKey;
use ControLlm\Configuration\LocksOptions;
use ControLlm\Configuration\RoutingOptions;
use ControLlm\Contracts\Execution\RetryEligibilityPolicy;
use ControLlm\Contracts\Routing\PurposeAliasResolver;
use ControLlm\Contracts\Routing\TargetEligibilityRule;
use ControLlm\Contracts\Routing\TargetScoringRule;
use ControLlm\Domain\Dto\Routing\RetryCandidate;
use ControLlm\Domain\Dto\Routing\RetryDecision;
use ControLlm\Domain\Dto\Routing\RoutingContext;
use ControLlm\Domain\Dto\Routing\RuleVerdict;
use ControLlm\Domain\Dto\Routing\TargetCandidate;
use ControLlm\Domain\Enums\PurposeAliasContext;
use ControLlm\Domain\Enums\ReceiptOutcome;
use ControLlm\Errors\RoutingAliasConflict;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use InvalidArgumentException;

it('builds deterministic advisory lock keys for global budget and spend scopes', function (): void {
    expect(SpendScopeLockKey::globalBudget())->toBe('controllm:global_budget')
        ->and(SpendScopeLockKey::for('doc_ver:42'))->toBe('controllm:scope:doc_ver:42')
        ->and(SpendScopeLockKey::for('doc_ver:42', new LocksOptions('custom_locks')))->toBe('custom_locks:scope:doc_ver:42')
        ->and(fn (): string => SpendScopeLockKey::for('   '))->toThrow(InvalidArgumentException::class);
});

it('enforces built-in Static eligibility rules deterministically', function (): void {
    $ctx = new RoutingContext(
        canonicalPurpose: 'extraction',
        complexityTier: 'medium',
        scopeKey: 'default',
        promptTokens: 50_000,
        excludedTargetIds: ['t-excluded'],
        attributes: ['estimated_output_tokens' => 10_000, 'openai_max_prompt_tokens' => 240_000],
    );

    $ready = new TargetCandidate(
        targetId: 't-1',
        accountId: 'a-1',
        providerKey: 'openai',
        modelKey: 'gpt-6.2-sol',
        billingTier: 'paid_standard',
        billingMode: 'metered_api',
        effectiveContextTokens: 1_050_000,
        capabilities: ['execution_via:direct_api'],
        priority: 10,
    );

    expect((new ActiveAvailabilityRule)->evaluate($ready, $ctx)->allowed)->toBeTrue()
        ->and((new ActiveAvailabilityRule)->evaluate(new TargetCandidate('t-excluded', 'a-1', 'openai', 'gpt-6.2-sol', 'paid_standard', 'metered_api', 1_000_000, [], 10), $ctx)->reasonCode)->toBe('excluded_target')
        ->and((new ActiveAvailabilityRule)->evaluate(new TargetCandidate('t-2', 'a-1', 'openai', 'gpt-6.2-sol', 'paid_standard', 'metered_api', 1_000_000, [], 10, locallyEnabled: false), $ctx)->reasonCode)->toBe('disabled')
        ->and((new ActiveAvailabilityRule)->evaluate(new TargetCandidate('t-3', 'a-1', 'openai', 'gpt-6.2-sol', 'paid_standard', 'metered_api', 1_000_000, [], 10, availability: 'auth_expired'), $ctx)->reasonCode)->toBe('target_unavailable:auth_expired');

    $tierRule = new BillingTierGuardRule;
    expect($tierRule->evaluate($ready, $ctx)->allowed)->toBeTrue()
        ->and($tierRule->evaluate(new TargetCandidate('t-free', 'a-1', 'gemini', 'gemini-4-hydrogen', LlmAccount::BANNED_BILLING_TIER, 'metered_api', 1_000_000, [], 10), $ctx)->reasonCode)->toBe('banned_billing_tier')
        ->and($tierRule->evaluate(new TargetCandidate('t-unv', 'a-1', 'gemini', 'gemini-4-hydrogen', 'unknown_unverified', 'metered_api', 1_000_000, [], 10), $ctx)->reasonCode)->toBe('banned_billing_tier')
        ->and($tierRule->evaluate(new TargetCandidate('t-cap', 'a-1', 'gemini', 'gemini-4-hydrogen', 'paid_standard', 'metered_api', 1_000_000, ['allows_free_tier_commercial'], 10), $ctx)->reasonCode)->toBe('banned_billing_tier');

    $paidFallbackRule = new PaidApiFallbackRule(new RoutingOptions(paidFallbackExemptPurposes: ['screening']));
    $noFallbackCtx = new RoutingContext('extraction', 'medium', 'default', allowPaidApiFallback: false);
    $exemptCtx = new RoutingContext('screening', 'triage', 'default', allowPaidApiFallback: false);
    expect($paidFallbackRule->evaluate($ready, $noFallbackCtx)->reasonCode)->toBe('paid_api_fallback_disabled')
        ->and($paidFallbackRule->evaluate($ready, $exemptCtx)->allowed)->toBeTrue();

    $contextRule = new ContextWindowRule;
    expect($contextRule->evaluate(new TargetCandidate('t-small', 'a-1', 'openai', 'gpt-6-luna', 'paid_standard', 'metered_api', 60_000, [], 10), $ctx)->reasonCode)->toBe('context_window_exceeded');

    $promptRule = new ProviderPromptLimitRule;
    $bigPromptCtx = new RoutingContext('extraction', 'medium', 'default', promptTokens: 250_000, attributes: ['openai_max_prompt_tokens' => 240_000]);
    expect($promptRule->evaluate($ready, $bigPromptCtx)->reasonCode)->toBe('openai_max_prompt_tokens_exceeded');
});

it('evaluates DefaultRetryEligibilityPolicy and strict AND composition', function (): void {
    $policy = new DefaultRetryEligibilityPolicy;

    expect($policy->decide(new RetryCandidate('c1', 'metered_api', 'paid_standard', ReceiptOutcome::NonbillableRetry))->allowed)->toBeTrue()
        ->and($policy->decide(new RetryCandidate('c2', 'metered_api', 'paid_standard', ReceiptOutcome::NonbillableCacheMiss))->allowed)->toBeTrue()
        ->and($policy->decide(new RetryCandidate('c3', 'subscription_quota', 'subscription_pro', ReceiptOutcome::BilledError, '0.00000000'))->allowed)->toBeTrue()
        ->and($policy->decide(new RetryCandidate('c4', 'subscription_quota', 'subscription_pro', ReceiptOutcome::BilledError, '0.01000000'))->reasonCode)->toBe('retry_charge_unproven')
        ->and($policy->decide(new RetryCandidate('c5', 'metered_api', 'paid_standard', ReceiptOutcome::BilledError, '0.00000000'))->reasonCode)->toBe('retry_charge_unproven')
        ->and($policy->decide(new RetryCandidate('c6', 'subscription_quota', LlmAccount::BANNED_BILLING_TIER, ReceiptOutcome::BilledError, '0'))->reasonCode)->toBe('banned_billing_tier');

    $strictHost = new class implements RetryEligibilityPolicy
    {
        public function decide(RetryCandidate $candidate): RetryDecision
        {
            return $candidate->failureCode === 'hard_stop'
                ? RetryDecision::deny('host_hard_stop')
                : RetryDecision::allow();
        }
    };

    $composite = new CompositeRetryEligibilityPolicy($policy, [$strictHost]);
    expect($composite->decide(new RetryCandidate('c7', 'subscription_quota', 'subscription_pro', ReceiptOutcome::BilledError, '0', 'hard_stop'))->reasonCode)->toBe('host_hard_stop')
        ->and($composite->decide(new RetryCandidate('c8', 'subscription_quota', 'subscription_pro', ReceiptOutcome::BilledError, '0', 'transient'))->allowed)->toBeTrue();
});

it('runs RoutingRulePipeline scoring summation and detects conflicting PurposeAliasResolvers', function (): void {
    $hostRule = new class implements TargetEligibilityRule
    {
        public function key(): string
        {
            return 'host_block';
        }

        public function evaluate(TargetCandidate $candidate, RoutingContext $context): RuleVerdict
        {
            return $candidate->modelKey === 'blocked-model'
                ? RuleVerdict::deny('host_blocked')
                : RuleVerdict::allow();
        }
    };

    $scoreA = new class implements TargetScoringRule
    {
        public function key(): string
        {
            return 'bonus_a';
        }

        public function score(TargetCandidate $candidate, RoutingContext $context): int
        {
            return 40;
        }
    };

    $scoreB = new class implements TargetScoringRule
    {
        public function key(): string
        {
            return 'bonus_b';
        }

        public function score(TargetCandidate $candidate, RoutingContext $context): int
        {
            return -15;
        }
    };

    $aliasOne = new class implements PurposeAliasResolver
    {
        public function canonicalPurpose(string $purpose, PurposeAliasContext $context): ?string
        {
            return $purpose === 'rows' ? 'extraction' : null;
        }
    };

    $aliasConflict = new class implements PurposeAliasResolver
    {
        public function canonicalPurpose(string $purpose, PurposeAliasContext $context): ?string
        {
            return $purpose === 'rows' ? 'different_purpose' : null;
        }
    };

    $pipeline = new RoutingRulePipeline(
        routingOptions: new RoutingOptions(aliasConflict: 'throw'),
        hostEligibilityRules: [$hostRule],
        scoringRules: [$scoreA, $scoreB],
        aliasResolvers: [$aliasOne, $aliasConflict],
    );

    $ctx = new RoutingContext('extraction', 'medium', 'default', allowPaidApiFallback: true);
    $ok = new TargetCandidate('t-1', 'a-1', 'openai', 'gpt-6.2-sol', 'paid_standard', 'metered_api', 1_050_000, [], 10);
    $blocked = new TargetCandidate('t-2', 'a-1', 'openai', 'blocked-model', 'paid_standard', 'metered_api', 1_050_000, [], 10);

    expect($pipeline->evaluateEligibility($ok, $ctx)->allowed)->toBeTrue()
        ->and($pipeline->evaluateEligibility($blocked, $ctx)->reasonCode)->toBe('host_blocked')
        ->and($pipeline->score($ok, $ctx))->toBe(25)
        ->and(fn (): string => $pipeline->canonicalPurpose('rows', PurposeAliasContext::PolicyLookup))->toThrow(RoutingAliasConflict::class);

    $firstWinsPipeline = new RoutingRulePipeline(
        routingOptions: new RoutingOptions(aliasConflict: 'first'),
        aliasResolvers: [$aliasOne, $aliasConflict],
    );
    expect($firstWinsPipeline->canonicalPurpose('rows', PurposeAliasContext::PolicyLookup))->toBe('extraction');
});
