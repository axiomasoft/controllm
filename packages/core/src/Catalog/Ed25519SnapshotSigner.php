<?php

declare(strict_types=1);

namespace ControLLM\Catalog;

use ControLLM\Contracts\Data\RateCardSnapshot;
use ControLLM\Contracts\Exceptions\InvalidRateCardSignatureException;
use ControLLM\Contracts\Support\CanonicalJson;

final readonly class Ed25519SnapshotSigner
{
    public function sign(RateCardSnapshot $snapshot, string $secretKeyBase64): RateCardSnapshot
    {
        $secretKey = base64_decode($secretKeyBase64, true);
        if (!is_string($secretKey) || strlen($secretKey) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new InvalidRateCardSignatureException('Invalid Ed25519 secret key.');
        }

        $canonical = CanonicalJson::encode($snapshot->unsignedPayload());
        $signature = sodium_crypto_sign_detached($canonical, $secretKey);

        return $snapshot->withSignature(base64_encode($signature));
    }
}
