<?php

declare(strict_types=1);

namespace ControLLM\Contracts\Contracts;

use ControLLM\Contracts\Data\NormalizedUsage;

interface UsageNormalizer
{
    /**
     * @param array<string, mixed> $providerPayload
     */
    public function normalize(string $provider, string $model, array $providerPayload): NormalizedUsage;
}
