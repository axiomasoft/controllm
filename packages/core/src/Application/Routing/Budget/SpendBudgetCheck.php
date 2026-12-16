<?php

declare(strict_types=1);

namespace ControLlm\Application\Routing\Budget;

use Carbon\CarbonImmutable;
use ControLlm\Application\Billing\AccountSpendWindowReader;
use ControLlm\Application\Billing\UsdCurrencyConverter;
use ControLlm\Domain\Dto\Requests\CostMath;
use ControLlm\Domain\Dto\Requests\FinancialAmount;
use ControLlm\Domain\Dto\Routing\TargetSelectionRequest;
use ControLlm\Errors\CurrencyConversionUnavailableException;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use ControLlm\Infrastructure\Eloquent\LlmRoutingPolicy;
use Packman\Attributes\Internal;

/**
 * Locked-phase spend-budget and exposure guard for `metered_api` accounts (not exposed as a host slot).
 *
 * @internal
 */
#[Internal]
final readonly class SpendBudgetCheck
{
    public function __construct(
        private AccountSpendWindowReader $spendReader,
    ) {}

    /**
     * @param  array<string, mixed>  $budgetSettings
     * @param  numeric-string  $upperBoundMicros  Upper bound in native currency micro-units (or USD micros when $currency === 'USD')
     */
    public function denyReason(
        TargetSelectionRequest $request,
        LlmRoutingPolicy $policy,
        LlmAccount $account,
        string $upperBoundMicros,
        CarbonImmutable $clock,
        array $budgetSettings,
        ?bool $hasBudgetAccount = null,
        string $currency = 'USD',
    ): ?string {
        if ($account->billing_mode !== 'metered_api') {
            return null;
        }

        if (! ($hasBudgetAccount ?? $this->spendReader->hasBudgetAccount($account->budget_account_id))) {
            return 'budget_account_missing';
        }

        $upperBoundUsdMicros = $upperBoundMicros;
        $normalizedCurrency = strtoupper(trim($currency));
        if ($normalizedCurrency !== 'USD' && bccomp($upperBoundMicros, '0', 0) > 0) {
            $rawRate = $budgetSettings['usd_to_rub_rate'] ?? 90.0;
            $usdToRubRate = is_float($rawRate) || is_int($rawRate) ? (float) $rawRate : (is_numeric($rawRate) ? (float) $rawRate : 0.0);
            $nativeAmount = FinancialAmount::normalize(bcdiv($upperBoundMicros, '1000000', 8));
            $converted = UsdCurrencyConverter::toUsdMicros($nativeAmount, $normalizedCurrency, $usdToRubRate, ceil: true);
            if ($converted === null) {
                return 'unsupported_currency_conversion';
            }
            $upperBoundUsdMicros = $converted;
        }

        if ($policy->max_cost_usd_micros !== null && bccomp($upperBoundUsdMicros, (string) $policy->max_cost_usd_micros, 0) > 0) {
            return 'policy_max_cost_exceeded';
        }

        try {
            $maxPerScopeRaw = $budgetSettings['max_cost_per_scope_usd'] ?? $budgetSettings['max_cost_per_document_usd'] ?? '2.50';
            $maxPerScopeUsd = is_string($maxPerScopeRaw) ? $maxPerScopeRaw : '2.50';
            $maxPerScopeMicros = (string) CostMath::usdStringToMicros(FinancialAmount::normalize($maxPerScopeUsd));
            $scopeSpent = $request->spendScopeKey !== null
                ? $this->spendReader->scopeSpentMicros($request->spendScopeKey)
                : '0';
            if (bccomp(bcadd($scopeSpent, $upperBoundUsdMicros, 0), $maxPerScopeMicros, 0) > 0) {
                return 'max_cost_per_scope_exceeded';
            }

            $remainingMicros = $this->spendReader->accountRemainingMicros($account);
            if ($remainingMicros !== null && (bccomp($remainingMicros, '0', 0) <= 0 || bccomp($remainingMicros, $upperBoundUsdMicros, 0) < 0)) {
                return 'insufficient_balance';
            }

            if ($account->daily_budget_micros !== null) {
                $accountDaily = $this->spendReader->accountDailySpentMicros($account, $clock);
                if (bccomp(bcadd($accountDaily, $upperBoundUsdMicros, 0), (string) $account->daily_budget_micros, 0) > 0) {
                    return 'account_daily_budget_exceeded';
                }
            }

            $globalCapUsd = is_string($budgetSettings['global_daily_spend_cap_usd'] ?? null)
                ? $budgetSettings['global_daily_spend_cap_usd']
                : '50.00';
            $globalCapMicros = (string) CostMath::usdStringToMicros(FinancialAmount::normalize($globalCapUsd));
            $globalDaily = $this->spendReader->globalDailySpentMicros($clock);
            if (bccomp(bcadd($globalDaily, $upperBoundUsdMicros, 0), $globalCapMicros, 0) > 0) {
                return 'global_daily_spend_cap_exceeded';
            }

            if ($account->ten_min_spend_guard_micros !== null) {
                $tenMinSpent = $this->spendReader->accountTenMinSpentMicros($account, $clock);
                if (bccomp(bcadd($tenMinSpent, $upperBoundUsdMicros, 0), (string) $account->ten_min_spend_guard_micros, 0) > 0) {
                    return 'ten_min_spend_guard_exceeded';
                }
            }
        } catch (CurrencyConversionUnavailableException) {
            return 'unsupported_currency_conversion';
        }

        return null;
    }
}
