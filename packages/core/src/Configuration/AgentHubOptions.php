<?php

declare(strict_types=1);

namespace ControLlm\Configuration;

use Override;
use Packman\Attributes\Api;
use Packman\Config\Contracts\OptionsFactory;
use Packman\Config\Data\SecretRef;
use Packman\Config\Laravel\ConfigurationValidator;

/**
 * Immutable AgentHub client and webhook configuration for `axiomasoft/controllm-core`.
 */
#[Api(since: '1.0')]
final readonly class AgentHubOptions implements OptionsFactory
{
    public function __construct(
        public bool $enabled = false,
        public bool $webhookRouteEnabled = false,
        public SecretRef $webhookSecret = new SecretRef(''),
        public string $defaultPreset = 'structured-document-extractor',
        public string $defaultClientId = 'controllm',
        public ?string $baseUrl = null,
        public SecretRef $token = new SecretRef(''),
    ) {}

    /** @param array<array-key, mixed> $config */
    #[Override]
    public static function fromArray(array $config, string $path = 'controllm.agenthub'): self
    {
        $validator = new ConfigurationValidator;
        $validator->rejectUnknownKeys($config, [
            'enabled',
            'webhook_route_enabled',
            'webhook_secret',
            'default_preset',
            'default_client_id',
            'base_url',
            'token',
        ], $path);

        $enabled = $config['enabled'] ?? false;
        if (! is_bool($enabled)) {
            $validator->add($path.'.enabled', 'must be a boolean');
            $enabled = false;
        }

        $webhookRouteEnabled = $config['webhook_route_enabled'] ?? false;
        if (! is_bool($webhookRouteEnabled)) {
            $validator->add($path.'.webhook_route_enabled', 'must be a boolean');
            $webhookRouteEnabled = false;
        }

        $rawSecret = $config['webhook_secret'] ?? '';
        $webhookSecret = new SecretRef(is_string($rawSecret) ? $rawSecret : '');
        if (! is_string($rawSecret)) {
            $validator->add($path.'.webhook_secret', 'must be a string');
        }

        $defaultPreset = $config['default_preset'] ?? 'structured-document-extractor';
        if (! is_string($defaultPreset) || trim($defaultPreset) === '') {
            $validator->add($path.'.default_preset', 'must be a non-empty preset name');
            $defaultPreset = 'structured-document-extractor';
        }

        $defaultClientId = $config['default_client_id'] ?? 'controllm';
        if (! is_string($defaultClientId) || trim($defaultClientId) === '') {
            $validator->add($path.'.default_client_id', 'must be a non-empty client identifier');
            $defaultClientId = 'controllm';
        }

        $baseUrl = $config['base_url'] ?? null;
        if ($baseUrl !== null && (! is_string($baseUrl) || trim($baseUrl) === '')) {
            $validator->add($path.'.base_url', 'must be null or a non-empty URL');
            $baseUrl = null;
        }

        $rawToken = $config['token'] ?? '';
        $token = new SecretRef(is_string($rawToken) ? $rawToken : '');
        if (! is_string($rawToken)) {
            $validator->add($path.'.token', 'must be a string');
        }

        $validator->failIfAny();

        return new self(
            enabled: $enabled,
            webhookRouteEnabled: $webhookRouteEnabled,
            webhookSecret: $webhookSecret,
            defaultPreset: $defaultPreset,
            defaultClientId: $defaultClientId,
            baseUrl: $baseUrl,
            token: $token,
        );
    }
}
