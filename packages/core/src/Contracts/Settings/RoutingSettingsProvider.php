<?php

declare(strict_types=1);

namespace ControLlm\Contracts\Settings;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface RoutingSettingsProvider
{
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
     *     agenthub_enabled: bool,
     *     agenthub_webhooks_enabled: bool,
     *     agenthub_poll_interval_seconds: int,
     *     agenthub_max_wait_seconds: int,
     *     agenthub_recovery_max_hours: int,
     *     enable_openai_prompt_caching: bool,
     *     openai_prompt_cache_ttl: string,
     *     openai_background_mode_tier: string,
     *     openai_max_prompt_tokens: int,
     *     gemini_whole_pdf_min_pages: int,
     *     enable_gemini_legacy_explicit_cache: bool
     * }
     */
    public function routing(): array;
}
