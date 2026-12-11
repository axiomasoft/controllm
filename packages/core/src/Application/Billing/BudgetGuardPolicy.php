<?php

declare(strict_types=1);

namespace ControLlm\Application\Billing;

use ControLlm\Contracts\Settings\RoutingSettingsProvider;
use Packman\Attributes\Api;

/**
 * Immutable budget guard and reconciliation policy thresholds with optional host provider override.
 */
#[Api(since: '1.0')]
final readonly class BudgetGuardPolicy
{
    public function __construct(
        public string $globalDailySpendCapUsd = '50.00',
        public string $maxCostPerScopeUsd = '2.50',
        public string $unknownExposureCapUsd = '5.00',
        public string $lowBalanceWarnUsd = '20.00',
        public string $lowBalanceCriticalUsd = '5.00',
        public bool $geminiPrepayAutoPauseOn402 = true,
        public string $openaiDataResidencyMultiplier = '1.0',
        public float $usdToRubRate = 90.0,
        public float $billingReconcileDriftWarnPct = 5.0,
    ) {}

    /**
     * @return array{
     *     global_daily_spend_cap_usd: string,
     *     max_cost_per_scope_usd: string,
     *     unknown_exposure_cap_usd: string,
     *     low_balance_warn_usd: string,
     *     low_balance_critical_usd: string,
     *     gemini_prepay_auto_pause_on_402: bool,
     *     openai_data_residency_multiplier: string,
     *     usd_to_rub_rate: float,
     *     billing_reconcile_drift_warn_pct: float
     * }
     */
    public function resolve(?RoutingSettingsProvider $provider = null): array
    {
        $defaults = [
            'global_daily_spend_cap_usd' => $this->globalDailySpendCapUsd,
            'max_cost_per_scope_usd' => $this->maxCostPerScopeUsd,
            'unknown_exposure_cap_usd' => $this->unknownExposureCapUsd,
            'low_balance_warn_usd' => $this->lowBalanceWarnUsd,
            'low_balance_critical_usd' => $this->lowBalanceCriticalUsd,
            'gemini_prepay_auto_pause_on_402' => $this->geminiPrepayAutoPauseOn402,
            'openai_data_residency_multiplier' => $this->openaiDataResidencyMultiplier,
            'usd_to_rub_rate' => $this->usdToRubRate,
            'billing_reconcile_drift_warn_pct' => $this->billingReconcileDriftWarnPct,
        ];

        if ($provider === null || ! method_exists($provider, 'budget')) {
            return $defaults;
        }

        /** @var mixed $raw */
        $raw = $provider->budget();
        if (! is_array($raw)) {
            return $defaults;
        }

        $maxPerScope = $raw['max_cost_per_scope_usd'] ?? ($raw['max_cost_per_document_usd'] ?? null);

        return [
            'global_daily_spend_cap_usd' => is_string($raw['global_daily_spend_cap_usd'] ?? null) ? $raw['global_daily_spend_cap_usd'] : $defaults['global_daily_spend_cap_usd'],
            'max_cost_per_scope_usd' => is_string($maxPerScope) ? $maxPerScope : $defaults['max_cost_per_scope_usd'],
            'unknown_exposure_cap_usd' => is_string($raw['unknown_exposure_cap_usd'] ?? null) ? $raw['unknown_exposure_cap_usd'] : $defaults['unknown_exposure_cap_usd'],
            'low_balance_warn_usd' => is_string($raw['low_balance_warn_usd'] ?? null) ? $raw['low_balance_warn_usd'] : $defaults['low_balance_warn_usd'],
            'low_balance_critical_usd' => is_string($raw['low_balance_critical_usd'] ?? null) ? $raw['low_balance_critical_usd'] : $defaults['low_balance_critical_usd'],
            'gemini_prepay_auto_pause_on_402' => is_bool($raw['gemini_prepay_auto_pause_on_402'] ?? null) ? $raw['gemini_prepay_auto_pause_on_402'] : $defaults['gemini_prepay_auto_pause_on_402'],
            'openai_data_residency_multiplier' => is_string($raw['openai_data_residency_multiplier'] ?? null) ? $raw['openai_data_residency_multiplier'] : $defaults['openai_data_residency_multiplier'],
            'usd_to_rub_rate' => is_int($raw['usd_to_rub_rate'] ?? null) || is_float($raw['usd_to_rub_rate'] ?? null) ? (float) $raw['usd_to_rub_rate'] : $defaults['usd_to_rub_rate'],
            'billing_reconcile_drift_warn_pct' => is_int($raw['billing_reconcile_drift_warn_pct'] ?? null) || is_float($raw['billing_reconcile_drift_warn_pct'] ?? null) ? (float) $raw['billing_reconcile_drift_warn_pct'] : $defaults['billing_reconcile_drift_warn_pct'],
        ];
    }
}
