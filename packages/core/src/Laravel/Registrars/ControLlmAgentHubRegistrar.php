<?php

declare(strict_types=1);

namespace ControLlm\Laravel\Registrars;

use ControLlm\Application\AgentHub\AgentHubCatalogSynchronizer;
use ControLlm\Application\AgentHub\AgentHubJobClient;
use ControLlm\Application\Schema\CanonicalSchemaValidator;
use ControLlm\Configuration\AgentHubOptions;
use ControLlm\Configuration\ControLlmOptions;
use ControLlm\Configuration\WireOptions;
use ControLlm\Contracts\AgentHub\AgentHubCatalogTransport;
use ControLlm\Contracts\AgentHub\AgentHubWebhookTransport;
use ControLlm\Contracts\AgentHub\AsyncOperationWake;
use ControLlm\Contracts\Security\CredentialResolver;
use ControLlm\Contracts\Security\SecretRedactor;
use ControLlm\Contracts\Settings\RoutingSettingsProvider;
use ControLlm\Infrastructure\AgentHub\NullAsyncOperationWake;
use ControLlm\Infrastructure\Repositories\Async\AsyncOperationRepository;
use ControLlm\Infrastructure\Repositories\Catalog\ExecutionTargetRepository;
use ControLlm\Infrastructure\Transport\DirectAgentHubCatalogTransport;
use ControLlm\Infrastructure\Transport\DirectAgentHubWebhookTransport;
use ControLlm\Infrastructure\Transport\ProviderEndpointPolicy;
use ControLlm\Laravel\Http\Controllers\AgentHubWebhookController;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Routing\Router;
use Override;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Foundation\Contracts\PackageRegistrar;

/**
 * Registers AgentHub async operations, catalog sync, direct transports, and opt-in webhook routing.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class ControLlmAgentHubRegistrar implements PackageRegistrar
{
    #[Override]
    public function register(Application $app): void
    {
        $app->bind(AsyncOperationRepository::class, static fn (Application $app): AsyncOperationRepository => new AsyncOperationRepository(
            options: $app->make(ControLlmOptions::class),
            routingSettings: $app->make(RoutingSettingsProvider::class),
            cacheFactory: $app->bound(CacheFactory::class) ? $app->make(CacheFactory::class) : null,
        ));

        $app->bind(AgentHubJobClient::class, static fn (Application $app): AgentHubJobClient => new AgentHubJobClient(
            wireOptions: $app->make(WireOptions::class),
            endpointPolicy: $app->make(ProviderEndpointPolicy::class),
            logger: ControLlmCatalogRegistrar::resolveLogger($app),
        ));

        $app->bindIf(AsyncOperationWake::class, NullAsyncOperationWake::class);
        $app->bindIf(AgentHubCatalogTransport::class, static fn (Application $app): AgentHubCatalogTransport => new DirectAgentHubCatalogTransport(
            client: $app->make(AgentHubJobClient::class),
            options: $app->make(AgentHubOptions::class),
            routingSettings: $app->make(RoutingSettingsProvider::class),
            endpointPolicy: $app->make(ProviderEndpointPolicy::class),
            redactor: $app->make(SecretRedactor::class),
        ));
        $app->bindIf(AgentHubWebhookTransport::class, static fn (Application $app): AgentHubWebhookTransport => new DirectAgentHubWebhookTransport(
            client: $app->make(AgentHubJobClient::class),
            options: $app->make(AgentHubOptions::class),
            routingSettings: $app->make(RoutingSettingsProvider::class),
            endpointPolicy: $app->make(ProviderEndpointPolicy::class),
            redactor: $app->make(SecretRedactor::class),
        ));

        $app->bind(AgentHubCatalogSynchronizer::class, static fn (Application $app): AgentHubCatalogSynchronizer => new AgentHubCatalogSynchronizer(
            transport: $app->make(AgentHubCatalogTransport::class),
            targets: $app->make(ExecutionTargetRepository::class),
            validator: $app->make(CanonicalSchemaValidator::class),
            logger: ControLlmCatalogRegistrar::resolveLogger($app),
        ));

        $app->bind(AgentHubWebhookController::class, static fn (Application $app): AgentHubWebhookController => new AgentHubWebhookController(
            operations: $app->make(AsyncOperationRepository::class),
            wake: $app->make(AsyncOperationWake::class),
            options: $app->make(ControLlmOptions::class),
            credentials: $app->make(CredentialResolver::class),
        ));
    }

    #[Override]
    public function boot(Application $app): void
    {
        if (! $app->make(ControLlmOptions::class)->agenthub->webhookRouteEnabled) {
            return;
        }

        if ($app->bound(Router::class) || $app->bound('router')) {
            /** @var Router $router */
            $router = $app->make(Router::class);
            $router->post('/api/agenthub/v1/webhook', [AgentHubWebhookController::class, 'handle'])
                ->name('controllm.agenthub.webhook');
        }
    }
}
