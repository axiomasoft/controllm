<?php

declare(strict_types=1);

namespace ControLlm\Application\Metering\Signing;

use InvalidArgumentException;
use Packman\Attributes\Api;
use SensitiveParameter;

/**
 * Ed25519 signing keypair container for issuing and verifying signed rate card snapshots.
 */
#[Api(since: '1.3')]
final readonly class Ed25519Keypair
{
    public function __construct(
        public string $keyId,
        public string $publicKeyBase64,
        #[SensitiveParameter] public string $secretKeyBase64,
    ) {
        if ($this->keyId === '' || $this->publicKeyBase64 === '' || $this->secretKeyBase64 === '') {
            throw new InvalidArgumentException('Ed25519Keypair requires non-empty keyId, publicKeyBase64, and secretKeyBase64.');
        }
    }

    public static function generate(string $keyId = 'issuer-key-1'): self
    {
        $pair = sodium_crypto_sign_keypair();
        $public = sodium_crypto_sign_publickey($pair);
        $secret = sodium_crypto_sign_secretkey($pair);

        try {
            return new self(
                keyId: $keyId,
                publicKeyBase64: base64_encode($public),
                secretKeyBase64: base64_encode($secret),
            );
        } finally {
            sodium_memzero($secret);
            sodium_memzero($pair);
        }
    }
}
