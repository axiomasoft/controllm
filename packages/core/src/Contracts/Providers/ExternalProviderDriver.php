<?php

declare(strict_types=1);

namespace ControLlm\Contracts\Providers;

use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\PricingSnapshot;
use ControLlm\Domain\Dto\Routing\ResolvedExecutionTarget;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Extended provider driver SPI allowing host applications to plug in custom asynchronous
 * or external gateway LLM providers without coupling ControLlm to any vendor name.
 */
#[Spi(kind: SpiKind::Implement, since: '1.1')]
interface ExternalProviderDriver extends ProviderDriver
{
    public function isAsyncPolling(): bool;

    public function resolveOrigin(ResolvedExecutionTarget $target, ?LlmAccount $account = null): ?string;

    public function defaultCredentialKey(): ?string;

    public function supportsPolicyMaxOutputTokens(): bool;

    /**
     * @param  array<string, mixed>  $pricingData
     */
    public function buildPricingSnapshot(LlmAccount $account, array $pricingData, string $serviceTier): ?PricingSnapshot;

    public function buildPinnedContext(
        ResolvedExecutionTarget $resolved,
        int $maxOutputTokens,
        string $routePolicyVersion,
    ): ?PinnedLlmContext;
}
