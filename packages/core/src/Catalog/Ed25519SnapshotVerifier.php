<?php

declare(strict_types=1);

namespace ControLLM\Catalog;

use ControLLM\Contracts\Contracts\IssuerSignatureVerifier;
use ControLLM\Contracts\Data\RateCardSnapshot;
use ControLLM\Contracts\Support\CanonicalJson;

final readonly class Ed25519SnapshotVerifier implements IssuerSignatureVerifier
{
    public function verify(RateCardSnapshot $snapshot, string $publicKeyBase64): bool
    {
        if ($snapshot->signature === null || $snapshot->signature === '') {
            return false;
        }

        $sig = base64_decode($snapshot->signature, true);
        $pk = base64_decode($publicKeyBase64, true);
        if (
            !is_string($sig)
            || !is_string($pk)
            || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES
            || strlen($pk) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
        ) {
            return false;
        }

        $canonical = CanonicalJson::encode($snapshot->unsignedPayload());

        return sodium_crypto_sign_verify_detached($sig, $canonical, $pk);
    }
}
