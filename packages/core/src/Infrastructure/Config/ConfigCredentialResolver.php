<?php

declare(strict_types=1);

namespace ControLlm\Infrastructure\Config;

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
        private ?Repository $config = null,
    ) {}

    #[Override]
    public function resolve(?string $credentialKey): ?string
    {
        if ($credentialKey === null || trim($credentialKey) === '') {
            return null;
        }

        $key = trim($credentialKey);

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
