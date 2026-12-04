<?php

declare(strict_types=1);

namespace ControLLM\Contracts\Contracts;

interface ReceiptPolicy
{
    public function requiresReceiptBeforeCapture(): bool;

    public function verifyDigest(string $canonicalJson, string $expectedSha256): bool;
}
