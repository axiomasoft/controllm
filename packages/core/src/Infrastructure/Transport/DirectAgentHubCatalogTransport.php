<?php

declare(strict_types=1);

namespace ControLlm\Infrastructure\Transport;

use ControLlm\Application\AgentHub\AgentHubConnection;
use ControLlm\Application\AgentHub\AgentHubJobClient;
use ControLlm\Configuration\AgentHubOptions;
use ControLlm\Contracts\AgentHub\AgentHubCatalogTransport;
use ControLlm\Contracts\Security\SecretRedactor;
use ControLlm\Contracts\Settings\RoutingSettingsProvider;
use Override;
use Packman\Attributes\Api;

/**
 * Direct HTTP implementation of AgentHubCatalogTransport SPI.
 */
#[Api(since: '1.0')]
final readonly class DirectAgentHubCatalogTransport implements AgentHubCatalogTransport
{
    public function __construct(
        private AgentHubJobClient $client = new AgentHubJobClient,
        private AgentHubOptions $options = new AgentHubOptions,
        private ?RoutingSettingsProvider $routingSettings = null,
        private ?ProviderEndpointPolicy $endpointPolicy = null,
        private ?SecretRedactor $redactor = null,
    ) {}

    #[Override]
    public function fetchCatalog(string $connectionId): array
    {
        $connection = AgentHubConnection::fromOptions(
            options: $this->options,
            routingSettings: $this->routingSettings,
            endpointPolicy: $this->endpointPolicy,
            redactor: $this->redactor,
            connectionId: $connectionId,
        );

        return $this->client->catalog($connection);
    }
}
