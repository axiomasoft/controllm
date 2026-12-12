<?php

declare(strict_types=1);

namespace ControLlm\Application\Providers;

use ControLlm\Domain\Dto\Routing\ResolvedExecutionTarget;
use ControLlm\Errors\OperationDenied;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use ControLlm\Infrastructure\Transport\ProviderEndpointPolicy;
use Packman\Attributes\Api;

/**
 * Resolves pinned provider API origins and transport capabilities without reading config() directly.
 */
#[Api(since: '1.0')]
final readonly class LlmProviderFactory
{
    private const array DEFAULT_ORIGINS = [
        'gemini' => 'https://generativelanguage.googleapis.com',
        'openai' => 'https://api.openai.com',
    ];

    public function __construct(
        private ProviderEndpointPolicy $endpointPolicy = new ProviderEndpointPolicy,
        private ?ProviderDriverRegistry $drivers = null,
    ) {}

    public function resolveOrigin(ResolvedExecutionTarget $target, ?LlmAccount $account = null): string
    {
        $resolvedAccount = $account ?? $target->account;
        $providerModel = $resolvedAccount->provider;
        $provider = $providerModel->code;

        $externalDriver = $this->drivers?->findExternalDriver($provider);
        if ($externalDriver !== null) {
            $driverOrigin = $externalDriver->resolveOrigin($target, $resolvedAccount);
            if (is_string($driverOrigin) && trim($driverOrigin) !== '') {
                $origin = rtrim(trim($driverOrigin), '/');
                $this->endpointPolicy->assertAllowed($origin);

                return $origin;
            }
        }

        $configuredBaseUrl = $providerModel->base_url;
        if (is_string($configuredBaseUrl) && trim($configuredBaseUrl) !== '') {
            $origin = rtrim(trim($configuredBaseUrl), '/');
            $this->endpointPolicy->assertAllowed($origin);

            return $origin;
        }

        $endpointOption = $providerModel->connection_config->get('endpoint');
        if (is_string($endpointOption) && trim($endpointOption) !== '') {
            $origin = rtrim(trim($endpointOption), '/');
            $this->endpointPolicy->assertAllowed($origin);

            return $origin;
        }

        if (isset(self::DEFAULT_ORIGINS[$provider])) {
            return self::DEFAULT_ORIGINS[$provider];
        }

        throw new OperationDenied('provider_origin_unresolved');
    }

    public function isAsyncPollingProvider(string $provider): bool
    {
        return $this->drivers?->isAsyncPolling($provider) ?? false;
    }
}
