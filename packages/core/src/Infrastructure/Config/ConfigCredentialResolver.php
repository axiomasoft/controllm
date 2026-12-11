<?php

declare(strict_types=1);

namespace ControLlm\Infrastructure\Config;

use ControLlm\Configuration\ControLlmOptions;
use ControLlm\Contracts\Security\CredentialResolver;
use Illuminate\Contracts\Config\Repository;
use Override;
use Packman\Attributes\Internal;
use Packman\Config\Data\SecretRef;

/**
 * Resolves provider credentials from compiled ControLlm options and configured Laravel config keys.
 *
 * @internal
 */
#[Internal]
final readonly class ConfigCredentialResolver implements CredentialResolver
{
    public function __construct(
        private ControLlmOptions $options = new ControLlmOptions,
        private ?Repository $config = null,
    ) {}

    #[Override]
    public function resolve(?string $credentialKey): ?string
    {
        if ($credentialKey === null || trim($credentialKey) === '') {
            return null;
        }

        $key = trim($credentialKey);

        if ($key === 'agenthub_default' && $this->options->agenthub->token->isPresent()) {
            return $this->options->agenthub->token->reveal();
        }

        if ($key === 'agenthub_webhook_secret' && $this->options->agenthub->webhookSecret->isPresent()) {
            return $this->options->agenthub->webhookSecret->reveal();
        }

        if ($this->config !== null) {
            foreach (["controllm.credentials.{$key}", "controllm_credentials.{$key}"] as $configPath) {
                $value = $this->config->get($configPath);
                if ($value instanceof SecretRef) {
                    return $value->isPresent() ? $value->reveal() : null;
                }
                if (is_string($value) && $value !== '') {
                    return $value;
                }
            }
        }

        return null;
    }
}
