<?php

declare(strict_types=1);

namespace ControLlm\Infrastructure\Config;

use ControLlm\Configuration\ControLlmOptions;
use ControLlm\Contracts\Settings\RoutingSettingsProvider;
use Illuminate\Contracts\Config\Repository;
use Override;
use Packman\Attributes\Internal;

/**
 * Default config-backed {@see RoutingSettingsProvider} returning baseline routing thresholds.
 *
 * @internal
 */
#[Internal]
final readonly class ConfigRoutingSettingsProvider implements RoutingSettingsProvider
{
    public function __construct(
        private ControLlmOptions $options = new ControLlmOptions,
        private ?Repository $config = null,
    ) {}

    /**
     * @return array{
     *     triage_model_key: string,
     *     triage_effort: string,
     *     prefer_subscription_quota_over_api: bool,
     *     allow_paid_api_fallback: bool,
     *     max_failover_hops: int,
     *     min_quota_5h_headroom: float,
     *     min_quota_7d_headroom: float,
     *     account_cooldown_default_seconds: int,
     *     external_gateway_enabled: bool,
     *     async_webhooks_enabled: bool,
     *     async_poll_interval_seconds: int,
     *     async_max_wait_seconds: int,
     *     async_recovery_max_hours: int,
     *     enable_openai_prompt_caching: bool,
     *     openai_prompt_cache_ttl: string,
     *     openai_background_mode_tier: string,
     *     openai_max_prompt_tokens: int,
     *     gemini_whole_pdf_min_pages: int,
     *     enable_gemini_legacy_explicit_cache: bool
     * }
     */
    #[Override]
    public function routing(): array
    {
        $overrides = $this->config !== null ? $this->config->get('controllm_routing', []) : [];
        $map = is_array($overrides) ? $overrides : [];

        return [
            'triage_model_key' => $this->stringValue($map, 'triage_model_key', 'gpt-6-luna'),
            'triage_effort' => $this->stringValue($map, 'triage_effort', 'none'),
            'prefer_subscription_quota_over_api' => $this->boolValue($map, 'prefer_subscription_quota_over_api', true),
            'allow_paid_api_fallback' => $this->boolValue($map, 'allow_paid_api_fallback', true),
            'max_failover_hops' => $this->intValue($map, 'max_failover_hops', $this->options->routing->maxFailoverAttempts),
            'min_quota_5h_headroom' => $this->floatValue($map, 'min_quota_5h_headroom', 0.06),
            'min_quota_7d_headroom' => $this->floatValue($map, 'min_quota_7d_headroom', 0.04),
            'account_cooldown_default_seconds' => $this->intValue($map, 'account_cooldown_default_seconds', 180),
            'external_gateway_enabled' => $this->boolValue($map, 'external_gateway_enabled', false),
            'async_webhooks_enabled' => $this->boolValue($map, 'async_webhooks_enabled', false),
            'async_poll_interval_seconds' => $this->intValue($map, 'async_poll_interval_seconds', 5),
            'async_max_wait_seconds' => $this->intValue($map, 'async_max_wait_seconds', 900),
            'async_recovery_max_hours' => $this->intValue($map, 'async_recovery_max_hours', 24),
            'enable_openai_prompt_caching' => $this->boolValue($map, 'enable_openai_prompt_caching', true),
            'openai_prompt_cache_ttl' => $this->stringValue($map, 'openai_prompt_cache_ttl', '30m'),
            'openai_background_mode_tier' => $this->stringValue($map, 'openai_background_mode_tier', 'standard'),
            'openai_max_prompt_tokens' => $this->intValue($map, 'openai_max_prompt_tokens', 240_000),
            'gemini_whole_pdf_min_pages' => $this->intValue($map, 'gemini_whole_pdf_min_pages', 75),
            'enable_gemini_legacy_explicit_cache' => $this->boolValue($map, 'enable_gemini_legacy_explicit_cache', false),
        ];
    }

    /** @param array<array-key, mixed> $map */
    private function stringValue(array $map, string $key, string $default): string
    {
        $value = $map[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : $default;
    }

    /** @param array<array-key, mixed> $map */
    private function boolValue(array $map, string $key, bool $default): bool
    {
        $value = $map[$key] ?? null;

        return is_bool($value) ? $value : $default;
    }

    /** @param array<array-key, mixed> $map */
    private function intValue(array $map, string $key, int $default): int
    {
        $value = $map[$key] ?? null;

        return is_int($value) ? $value : $default;
    }

    /** @param array<array-key, mixed> $map */
    private function floatValue(array $map, string $key, float $default): float
    {
        $value = $map[$key] ?? null;

        return (is_int($value) || is_float($value)) && is_finite((float) $value) ? (float) $value : $default;
    }
}
