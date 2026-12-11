<?php

declare(strict_types=1);

namespace ControLlm\Application\Routing;

use Carbon\CarbonImmutable;
use ControLlm\Application\AgentHub\AgentHubConnection;
use ControLlm\Application\Providers\GeminiGenerateContentClient;
use ControLlm\Application\Providers\OpenAiResponsesClient;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Configuration\AgentHubOptions;
use ControLlm\Contracts\Security\SecretRedactor;
use ControLlm\Contracts\Settings\RoutingSettingsProvider;
use ControLlm\Domain\Dto\AgentHub\AgentHubPricing;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\PricingSnapshot;
use ControLlm\Domain\Dto\Routing\ResolvedExecutionTarget;
use ControLlm\Domain\Dto\Routing\TargetSelectionRequest;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Infrastructure\Eloquent\ExecutionTarget;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use ControLlm\Infrastructure\Eloquent\LlmModel;
use ControLlm\Infrastructure\Eloquent\LlmRoutingPolicy;
use InvalidArgumentException;
use Packman\Attributes\Internal;
use Throwable;

/**
 * Builds immutable {@see PricingSnapshot}, allowed reasoning effort, and {@see PinnedLlmContext}
 * for resolved routing targets.
 *
 * @internal
 */
#[Internal]
final readonly class PricingSnapshotFactory
{
    /**
     * @return string|null|false false means policy/model effort rules reject this target.
     */
    public function resolveAllowedEffort(LlmModel $model, ExecutionTarget $target, LlmRoutingPolicy $policy, string $driver): string|null|false
    {
        $allowed = $target->effectiveAllowedEfforts();
        $isValidForCandidate = static function (string $candidate) use ($model, $target, $allowed, $driver): bool {
            if ($allowed !== [] && ! in_array($candidate, $allowed, true)) {
                return false;
            }

            if ($driver === 'agenthub') {
                return in_array($candidate, ['low', 'medium', 'high', 'xhigh', 'max'], true);
            }

            if ($model->vendor === 'openai') {
                return OpenAiResponsesClient::isAllowedEffort($model->model_key, $candidate)
                    && OpenAiResponsesClient::isAllowedEffort($target->remote_model_id, $candidate);
            }

            if ($model->vendor === 'gemini') {
                if (in_array($candidate, ['none', 'minimal'], true)) {
                    return false;
                }
                $normalized = $candidate === 'max' ? 'xhigh' : $candidate;

                return GeminiGenerateContentClient::isAllowedThinkingLevel($model->model_key, $normalized)
                    && GeminiGenerateContentClient::isAllowedThinkingLevel($target->remote_model_id, $normalized);
            }

            return true;
        };

        if ($policy->effort !== null) {
            return $isValidForCandidate($policy->effort) ? $policy->effort : false;
        }

        $defaultEffort = $target->effectiveDefaultEffort();
        if ($defaultEffort === null) {
            return null;
        }

        return $isValidForCandidate($defaultEffort) ? $defaultEffort : false;
    }

    /**
     * @param  array<string, mixed>  $capabilities
     * @param  array<string, mixed>  $routingSettings
     * @param  array<string, mixed>  $budgetSettings
     * @return array{0: PricingSnapshot, 1: string, 2: string}
     */
    public function build(
        TargetSelectionRequest $request,
        LlmRoutingPolicy $policy,
        ExecutionTarget $target,
        LlmAccount $account,
        LlmModel $model,
        array $capabilities,
        array $routingSettings,
        array $budgetSettings,
        CarbonImmutable $clock,
        ?string $resolvedEffort = null,
    ): array {
        $pricingData = $target->effectivePricing();

        $rawServiceTier = $policy->getAttribute('service_tier');
        $serviceTier = is_string($rawServiceTier) && $rawServiceTier !== ''
            ? $rawServiceTier
            : 'standard';
        if ($request->isBackgroundRun && $model->vendor === 'openai') {
            $configuredTier = is_string($routingSettings['openai_background_mode_tier'] ?? null)
                ? $routingSettings['openai_background_mode_tier']
                : 'standard';
            $tierSupported = match ($configuredTier) {
                'batch' => ($capabilities['supports_batch_api'] ?? false) === true,
                'flex' => ($capabilities['supports_flex_tier'] ?? false) === true,
                'bg_2h', 'bg_8h' => ($capabilities['supports_background_mode'] ?? false) === true,
                default => true,
            };
            if ($tierSupported) {
                $serviceTier = $configuredTier;
            }
        }

        $tierMultiplierKey = match ($serviceTier) {
            'batch' => 'batch_multiplier',
            'flex' => 'flex_multiplier',
            'bg_2h' => 'bg_2h_multiplier',
            'bg_8h' => 'bg_8h_multiplier',
            'priority' => 'priority_multiplier',
            default => null,
        };
        $rawTierMult = $tierMultiplierKey !== null ? ($pricingData[$tierMultiplierKey] ?? null) : null;
        $tierMultiplier = is_string($rawTierMult) && $rawTierMult !== '' ? $rawTierMult : '1.0';

        $regionalMultiplier = '1.0';
        if ($model->vendor === 'openai' && $account->execution_via === 'direct_api') {
            $rawRegional = $budgetSettings['openai_data_residency_multiplier']
                ?? $account->provider->connection_config->get('data_residency_multiplier')
                ?? '1.0';
            if (is_string($rawRegional) && $rawRegional !== '') {
                $regionalMultiplier = $rawRegional;
            }
        }

        $plannedCacheTtl = 'none';
        $promptCachingEnabled = (bool) ($routingSettings['enable_openai_prompt_caching'] ?? true);
        $supportsBreakpoints = ($capabilities['prompt_cache_breakpoints'] ?? false) === true;
        if ($request->expectedPrefixReuses >= 2 && $model->vendor === 'openai' && $promptCachingEnabled && $supportsBreakpoints) {
            $candidateTtl = is_string($routingSettings['openai_prompt_cache_ttl'] ?? null)
                ? $routingSettings['openai_prompt_cache_ttl']
                : '30m';
            $supportedTtls = is_array($capabilities['prompt_cache_ttls'] ?? null) ? $capabilities['prompt_cache_ttls'] : [];
            if (in_array($candidateTtl, $supportedTtls, true)) {
                $hasRate = match ($candidateTtl) {
                    '30m' => isset($pricingData['cache_write_30m_per_1m']) || isset($pricingData['cache_write_30m_per_1m_usd']),
                    '12h' => isset($pricingData['cache_write_12h_per_1m']) || isset($pricingData['cache_write_12h_per_1m_usd']),
                    default => false,
                };
                if ($hasRate) {
                    $plannedCacheTtl = $candidateTtl;
                }
            }
        }

        if ($account->provider->driver === 'agenthub') {
            $agentHubPricing = match ($account->billing_mode) {
                'subscription_quota' => new PricingSnapshot(
                    currency: 'USD',
                    version: 'agenthub/1',
                    purpose: OperationPurpose::Generate,
                    inputMaxTokens: 0,
                    outputMaxTokens: 0,
                    thinkingMaxTokens: 0,
                    thinkingIncludedInOutput: false,
                    inputPerMillion: 0,
                    outputPerMillion: 0,
                    thinkingPerMillion: 0,
                    fixedCharge: 0,
                    cacheCreateCharge: 0,
                    storageTokenHoursMax: 0,
                    storagePerTokenHour: 0,
                    boundEvidence: 'agenthub:subscription_quota:strict',
                    validUntil: '9999-12-31T00:00:00Z',
                ),
                'metered_api' => AgentHubPricing::metered($pricingData),
                default => throw new InvalidArgumentException('Unsupported AgentHub billing mode.'),
            };

            return [$agentHubPricing, 'none', $serviceTier];
        }

        $maxOutputCap = $policy->max_output_tokens !== null
            ? min($policy->max_output_tokens, $model->max_output_tokens)
            : $model->max_output_tokens;
        $outputMaxTokens = max(1, $request->estimatedOutputTokens > 0
            ? min($request->estimatedOutputTokens, $maxOutputCap)
            : $maxOutputCap);

        $thinkingIncludedInOutput = (bool) ($pricingData['thinking_included_in_output'] ?? $model->thinkingIncludedInOutput());
        $thinkingMaxTokens = 0;
        if (! $thinkingIncludedInOutput
            && (($resolvedEffort !== null && ! in_array($resolvedEffort, ['none'], true))
                || GeminiGenerateContentClient::isGemini4($model->model_key))) {
            $thinkingMaxTokens = $outputMaxTokens;
        }

        $currency = is_string($pricingData['currency'] ?? null) && $pricingData['currency'] !== ''
            ? $pricingData['currency']
            : 'USD';

        $pricing = new PricingSnapshot(
            currency: $currency,
            version: 'catalog/2',
            purpose: OperationPurpose::Generate,
            inputMaxTokens: $request->estimatedInputTokens,
            outputMaxTokens: $outputMaxTokens,
            thinkingMaxTokens: $thinkingMaxTokens,
            thinkingIncludedInOutput: $thinkingIncludedInOutput,
            inputPerMillion: $this->pricingInt($pricingData, 'input_per_1m', $model->inputPer1mMicros()),
            outputPerMillion: $this->pricingInt($pricingData, 'output_per_1m', $model->outputPer1mMicros()),
            thinkingPerMillion: $this->pricingInt($pricingData, 'thinking_per_1m', $model->thinkingPer1mMicros()),
            fixedCharge: 0,
            cacheCreateCharge: 0,
            storageTokenHoursMax: 0,
            storagePerTokenHour: 0,
            boundEvidence: 'smart_routing:'.$model->model_key.':'.$target->id,
            validUntil: $clock->addDay()->toIso8601String(),
            cachedInputPerMillion: $this->pricingInt($pricingData, 'cached_input_per_1m', $model->cachedInputPer1mMicros()),
            schemaVersion: 2,
            cacheWrite30mPerMillion: $this->nullablePricingInt($pricingData, 'cache_write_30m_per_1m', $model->cacheWrite30mPer1mMicros()),
            cacheWrite12hPerMillion: $this->nullablePricingInt($pricingData, 'cache_write_12h_per_1m', $model->cacheWrite12hPer1mMicros()),
            longContextThresholdTokens: $model->long_context_threshold_tokens,
            longContextInputMultiplier: is_string($pricingData['long_context_input_multiplier'] ?? null)
                ? $pricingData['long_context_input_multiplier']
                : $model->longContextInputMultiplier(),
            longContextOutputMultiplier: is_string($pricingData['long_context_output_multiplier'] ?? null)
                ? $pricingData['long_context_output_multiplier']
                : $model->longContextOutputMultiplier(),
            serviceTier: $serviceTier,
            tierMultiplier: $tierMultiplier,
            regionalMultiplier: $regionalMultiplier,
            plannedCacheTtl: $plannedCacheTtl,
        );

        return [$pricing, $plannedCacheTtl, $serviceTier];
    }

    public static function toPinnedContext(
        ResolvedExecutionTarget $resolved,
        string $routePolicyVersion = 'smart/1',
        ?AgentHubOptions $agentHubOptions = null,
        ?RoutingSettingsProvider $routingSettings = null,
        ?SecretRedactor $redactor = null,
    ): PinnedLlmContext {
        $driver = $resolved->account->provider->driver;
        $maxOutputTokens = max(1, $resolved->pricing->outputMaxTokens);
        $rawApiVersion = $resolved->account->provider->connection_config->get('api_version');
        $apiVersion = is_string($rawApiVersion) && $rawApiVersion !== '' ? $rawApiVersion : 'v1';

        if ($driver === 'openai') {
            $mergedCapabilities = [
                ...($resolved->model->capabilities ?? []),
                ...($resolved->target->capabilities_override ?? []),
            ];
            $supportsBreakpoints = ($mergedCapabilities['prompt_cache_breakpoints'] ?? false) === true;
            $supportedTtls = array_values(array_filter(
                is_array($mergedCapabilities['prompt_cache_ttls'] ?? null) ? $mergedCapabilities['prompt_cache_ttls'] : [],
                static fn (mixed $v): bool => is_string($v) && $v !== '',
            ));
            $options = [
                'max_output_tokens' => $maxOutputTokens,
                'expected_prefix_reuses' => $resolved->plannedCacheTtl !== 'none'
                    ? max(2, $resolved->expectedPrefixReuses)
                    : 1,
                'prompt_cache_breakpoints' => $supportsBreakpoints,
                'prompt_cache_ttls' => implode(',', $supportedTtls),
            ];

            if ($resolved->plannedCacheTtl !== 'none') {
                $options['prompt_cache_ttl'] = $resolved->plannedCacheTtl;
            }

            $mappedTier = match ($resolved->serviceTier) {
                'standard' => 'default',
                'auto', 'default', 'flex', 'priority', 'scale' => $resolved->serviceTier,
                default => null,
            };
            if ($mappedTier !== null) {
                $options['service_tier'] = $mappedTier;
            }

            $thinking = $resolved->resolvedEffort !== null
                ? ['effort' => $resolved->resolvedEffort]
                : [];

            return new PinnedLlmContext(
                provider: $driver,
                account: $resolved->account->budget_account_id,
                apiVersion: $apiVersion,
                model: $resolved->model->model_key,
                routePolicyVersion: $routePolicyVersion,
                options: $options,
                thinking: $thinking,
                catalogAccountId: $resolved->account->id,
                billingMode: $resolved->account->billing_mode,
                billingTier: $resolved->account->billing_tier,
            );
        }

        if ($driver === 'gemini') {
            if (GeminiGenerateContentClient::isGemini4($resolved->model->model_key)) {
                $apiVersion = 'v1';
            }

            $apiSurface = $resolved->apiSurface ?? ($resolved->inputMode === 'whole_pdf_interactions' ? 'interactions' : 'generate_content');
            $options = [
                'max_output_tokens' => $maxOutputTokens,
                'api_surface' => $apiSurface,
            ];

            $thinking = [];
            if ($resolved->resolvedEffort !== null && ! in_array($resolved->resolvedEffort, ['none', 'minimal'], true)) {
                $thinking = ['level' => $resolved->resolvedEffort === 'max' ? 'xhigh' : $resolved->resolvedEffort];
            }

            return new PinnedLlmContext(
                provider: $driver,
                account: $resolved->account->budget_account_id,
                apiVersion: $apiVersion,
                model: $resolved->model->model_key,
                routePolicyVersion: $routePolicyVersion,
                options: $options,
                thinking: $thinking,
                catalogAccountId: $resolved->account->id,
                billingMode: $resolved->account->billing_mode,
                billingTier: $resolved->account->billing_tier,
            );
        }

        if ($driver === 'agenthub') {
            $connectionId = $resolved->account->remote_connection_id ?? 'default';
            $hubAccount = $resolved->account->budget_account_id;
            $hubOrigin = $resolved->account->provider->base_url ?? '';
            if ($hubOrigin === '' && $agentHubOptions !== null) {
                try {
                    $configured = AgentHubConnection::fromOptions(
                        options: $agentHubOptions,
                        routingSettings: $routingSettings,
                        redactor: $redactor,
                        connectionId: $connectionId,
                    );
                    $hubOrigin = $configured->origin();
                } catch (Throwable) {
                    $hubOrigin = '';
                }
            }

            $options = [
                'connection_id' => $connectionId,
                'remote_account_id' => $resolved->account->remote_account_id,
                'remote_provider' => $resolved->account->remote_provider ?? 'agenthub',
                'billing_mode' => $resolved->account->billing_mode,
                'failover_policy' => 'none',
                'input_mode' => $resolved->inputMode,
            ];
            if ($hubOrigin !== '') {
                $options['origin'] = $hubOrigin;
            }
            if ($resolved->account->billing_mode === 'metered_api') {
                $options['agenthub_pricing'] = CanonicalJson::encode($resolved->target->effectivePricing());
            }

            $thinking = $resolved->resolvedEffort !== null
                ? ['effort' => $resolved->resolvedEffort]
                : [];

            return new PinnedLlmContext(
                provider: $driver,
                account: $hubAccount,
                apiVersion: $apiVersion,
                model: $resolved->model->model_key,
                routePolicyVersion: $routePolicyVersion,
                options: $options,
                thinking: $thinking,
                catalogAccountId: $resolved->account->id,
                billingMode: $resolved->account->billing_mode,
                billingTier: $resolved->account->billing_tier,
            );
        }

        $options = ['max_output_tokens' => $maxOutputTokens];
        $thinking = $resolved->resolvedEffort !== null
            ? ['effort' => $resolved->resolvedEffort]
            : [];

        return new PinnedLlmContext(
            provider: $driver,
            account: $resolved->account->budget_account_id,
            apiVersion: $apiVersion,
            model: $resolved->model->model_key,
            routePolicyVersion: $routePolicyVersion,
            options: $options,
            thinking: $thinking,
            catalogAccountId: $resolved->account->id,
            billingMode: $resolved->account->billing_mode,
            billingTier: $resolved->account->billing_tier,
        );
    }

    /**
     * @param  array<string, mixed>  $pricingData
     */
    private function pricingInt(array $pricingData, string $key, int $fallback): int
    {
        $val = $pricingData[$key] ?? null;
        if (is_int($val)) {
            return $val;
        }

        return is_numeric($val) ? (int) $val : $fallback;
    }

    /**
     * @param  array<string, mixed>  $pricingData
     */
    private function nullablePricingInt(array $pricingData, string $key, ?int $fallback): ?int
    {
        $val = $pricingData[$key] ?? null;
        if (is_int($val)) {
            return $val;
        }

        return is_numeric($val) ? (int) $val : $fallback;
    }
}
