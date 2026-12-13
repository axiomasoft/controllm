<?php

declare(strict_types=1);

namespace ControLlm\Application\Routing\Budget;

use Carbon\CarbonImmutable;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use ControLlm\Infrastructure\Eloquent\LlmAccountQuotaSnapshot;
use Packman\Attributes\Internal;

/**
 * Locked-phase quota snapshot and headroom check (not exposed as a host slot).
 *
 * @internal
 */
#[Internal]
final readonly class QuotaWindowCheck
{
    /**
     * @param  array<string, mixed>  $routingSettings
     */
    public function denyReason(
        LlmAccount $account,
        ?LlmAccountQuotaSnapshot $snapshot,
        CarbonImmutable $clock,
        array $routingSettings,
    ): ?string {
        if ($snapshot?->cooldown_until !== null && $snapshot->cooldown_until->gt($clock)) {
            return 'quota_group_cooldown';
        }

        if ($account->billing_mode !== 'subscription_quota' || $snapshot === null) {
            return null;
        }

        if ($snapshot->window_5h_state === 'exhausted' || $snapshot->window_7d_state === 'exhausted') {
            return 'quota_exhausted';
        }

        foreach ($snapshot->extra_windows as $extraWindow) {
            $state = $extraWindow['window_state'] ?? null;
            if (is_string($state) && strtolower($state) === 'exhausted') {
                return 'quota_exhausted';
            }
        }

        if ($snapshot->window_5h_used_fraction !== null) {
            $used5h = sprintf('%.6F', $snapshot->window_5h_used_fraction);
            $rawMin5h = $routingSettings['min_quota_5h_headroom'] ?? 0.06;
            $min5h = sprintf('%.6F', is_numeric($rawMin5h) ? (float) $rawMin5h : 0.06);
            if (bccomp(bcsub('1.000000', $used5h, 6), $min5h, 6) <= 0) {
                return 'quota_5h_headroom_low';
            }
        }

        if ($snapshot->window_7d_used_fraction !== null) {
            $used7d = sprintf('%.6F', $snapshot->window_7d_used_fraction);
            $rawMin7d = $routingSettings['min_quota_7d_headroom'] ?? 0.04;
            $min7d = sprintf('%.6F', is_numeric($rawMin7d) ? (float) $rawMin7d : 0.04);
            if (bccomp(bcsub('1.000000', $used7d, 6), $min7d, 6) <= 0) {
                return 'quota_7d_headroom_low';
            }
        }

        return null;
    }
}
