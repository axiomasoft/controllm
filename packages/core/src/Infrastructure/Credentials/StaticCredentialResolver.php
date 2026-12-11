<?php

declare(strict_types=1);

namespace ControLlm\Infrastructure\Credentials;

use ControLlm\Contracts\Security\CredentialResolver;
use Override;
use Packman\Attributes\Api;
use Packman\Config\Data\SecretRef;
use SensitiveParameter;

/**
 * In-memory credential resolver backed by explicit secret references (no ambient config access).
 */
#[Api(since: '1.0')]
final readonly class StaticCredentialResolver implements CredentialResolver
{
    /** @param array<string, SecretRef|string> $credentials */
    public function __construct(
        #[SensitiveParameter]
        private array $credentials = [],
    ) {}

    #[Override]
    public function resolve(?string $credentialKey): ?string
    {
        if ($credentialKey === null || trim($credentialKey) === '') {
            return null;
        }

        $value = $this->credentials[trim($credentialKey)] ?? null;
        if ($value instanceof SecretRef) {
            return $value->isPresent() ? $value->reveal() : null;
        }

        return is_string($value) && $value !== '' ? $value : null;
    }
}
