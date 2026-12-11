<?php

declare(strict_types=1);

namespace ControLlm\Laravel\Console;

use ControLlm\Application\AgentHub\AgentHubConnection;
use ControLlm\Configuration\ControLlmOptions;
use ControLlm\Contracts\AgentHub\AgentHubWebhookTransport;
use ControLlm\Contracts\Security\SecretRedactor;
use ControLlm\Contracts\Settings\RoutingSettingsProvider;
use ControLlm\Errors\OperationDenied;
use ControLlm\Infrastructure\Eloquent\Provider;
use ControLlm\Infrastructure\Transport\ProviderEndpointPolicy;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use JsonException;
use Packman\Attributes\Api;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Registers the inbound ControLlm AgentHub webhook callback URL and records non-secret endpoint metadata.
 */
#[Api(since: '1.0')]
#[AsCommand(name: 'llm:agenthub:register-webhook')]
final class RegisterAgentHubWebhookCommand extends Command
{
    protected $signature = 'llm:agenthub:register-webhook
        {--connection=default : AgentHub connection identifier}
        {--url= : Explicit http/https webhook callback URL}';

    protected $description = 'Register or synchronize the inbound AgentHub webhook endpoint';

    public function handle(
        AgentHubWebhookTransport $transport,
        ControLlmOptions $options,
        RoutingSettingsProvider $routingSettings,
        ProviderEndpointPolicy $endpointPolicy,
        SecretRedactor $redactor,
    ): int {
        $rawConnection = $this->option('connection');
        $connectionId = is_string($rawConnection) && trim($rawConnection) !== '' ? trim($rawConnection) : 'default';

        try {
            $connection = AgentHubConnection::fromOptions(
                options: $options->agenthub,
                routingSettings: $routingSettings,
                endpointPolicy: $endpointPolicy,
                redactor: $redactor,
                connectionId: $connectionId,
            );
        } catch (OperationDenied $denied) {
            $this->error('AgentHub connection is not configured: '.$denied->getMessage());

            return self::FAILURE;
        }

        $webhookUrl = $this->resolveWebhookUrl($connectionId);
        if ($webhookUrl === null) {
            $this->error('Invalid or missing webhook URL. Pass --url=https://... to register.');

            return self::INVALID;
        }

        $secret = $connection->webhookSecret();
        $result = $transport->registerWebhook($connectionId, $webhookUrl, $secret);
        if ($result['status'] < 200 || $result['status'] >= 300) {
            $this->error(sprintf('Failed to register AgentHub webhook (HTTP %d).', $result['status']));

            return self::FAILURE;
        }

        try {
            $decoded = json_decode($result['body'], associative: true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $this->error('AgentHub returned invalid JSON when registering webhook.');

            return self::FAILURE;
        }

        if (! is_array($decoded)) {
            $this->error('AgentHub returned an unexpected JSON payload when registering webhook.');

            return self::FAILURE;
        }

        $endpointId = is_string($decoded['id'] ?? null) ? $decoded['id'] : '';
        if ($endpointId === '') {
            $this->error('AgentHub webhook registration response is missing endpoint id.');

            return self::FAILURE;
        }

        $finalUrl = is_string($decoded['url'] ?? null) && $decoded['url'] !== ''
            ? $decoded['url']
            : $webhookUrl;

        if (! $this->persistEndpointMetadata($options, $connectionId, $endpointId, $finalUrl)) {
            return self::FAILURE;
        }

        $this->info("Registered AgentHub webhook {$endpointId} ({$finalUrl}).");

        return self::SUCCESS;
    }

    private function resolveWebhookUrl(string $connectionId): ?string
    {
        $override = $this->option('url');
        if (! is_string($override) || trim($override) === '') {
            return null;
        }

        $validated = filter_var(trim($override), FILTER_VALIDATE_URL);
        if (! is_string($validated)) {
            return null;
        }

        $scheme = strtolower((string) parse_url($validated, PHP_URL_SCHEME));
        if (! in_array($scheme, ['http', 'https'], true)) {
            return null;
        }

        if ($connectionId === 'default' || str_contains($validated, 'connection=')) {
            return $validated;
        }

        return $validated.(str_contains($validated, '?') ? '&' : '?').'connection='.rawurlencode($connectionId);
    }

    private function persistEndpointMetadata(ControLlmOptions $options, string $connectionId, string $endpointId, string $url): bool
    {
        return DB::connection($options->connection)->transaction(function () use ($options, $connectionId, $endpointId, $url): bool {
            $providerQuery = Provider::on($options->connection)->where('code', 'agenthub');
            $providerQuery->getQuery()->lockForUpdate();
            /** @var Provider|null $provider */
            $provider = $providerQuery->first();
            if ($provider === null) {
                $this->error("Provider 'agenthub' was not found.");

                return false;
            }

            $config = $provider->connection_config ?? collect();
            $endpoints = $config->get('webhook_endpoints', []);
            if (! is_array($endpoints)) {
                $endpoints = [];
            }

            $endpoints[$connectionId] = [
                'id' => $endpointId,
                'url' => $url,
            ];

            $config->put('connection_id', $connectionId);
            $config->put('webhook_endpoint_id', $endpointId);
            $config->put('webhook_endpoints', $endpoints);
            $config->forget('signing_secret');
            $config->forget('webhook_secret');

            $provider->connection_config = $config;
            $provider->save();

            return true;
        });
    }
}
