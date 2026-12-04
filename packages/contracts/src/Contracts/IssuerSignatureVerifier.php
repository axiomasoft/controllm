<?php

declare(strict_types=1);

namespace ControLLM\Contracts\Contracts;

use ControLLM\Contracts\Data\RateCardSnapshot;

interface IssuerSignatureVerifier
{
    public function verify(RateCardSnapshot $snapshot, string $publicKeyBase64): bool;
}
