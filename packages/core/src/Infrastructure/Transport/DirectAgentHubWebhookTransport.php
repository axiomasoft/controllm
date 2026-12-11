<?php

declare(strict_types=1);

namespace ControLlm\Infrastructure\Transport;

use ControLlm\Application\AgentHub\AgentHubConnection;
use ControLlm\Application\AgentHub\AgentHubJobClient;
use ControLlm\Configuration\AgentHubOptions;
use ControLlm\Contracts\AgentHub\AgentHubWebhookTransport;
use ControLlm\Contracts\Security\SecretRedactor;
use ControLlm\Contracts\Settings\RoutingSettingsProvider;
use Override;
use Packman\Attributes\Api;

/**
 * Direct HTTP implementation of AgentHubWebhookTransport SPI.
 */
#[Api(since: '1.0')]
final readonly class DirectAgentHubWebhookTransport implements AgentHubWebhookTransport
{
    public function __construct(
        private AgentHubJobClient $client = new AgentHubJobClient,
        private AgentHubOptions $options = new AgentHubOptions,
        private ?RoutingSettingsProvider $routingSettings = null,
        private ?ProviderEndpointPolicy $endpointPolicy = null,
        private ?SecretRedactor $redactor = null,
    ) {}

    #[Override]
    public function registerWebhook(string $connectionId, string $webhookUrl, string $secret): array
    {
        $connection = AgentHubConnection::fromOptions(
            options: $this->options,
            routingSettings: $this->routingSettings,
            endpointPolicy: $this->endpointPolicy,
            redactor: $this->redactor,
            connectionId: $connectionId,
        );

        return $this->client->registerWebhook($connection, $webhookUrl, $secret);
    }
}
