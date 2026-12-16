<?php

declare(strict_types=1);

namespace ControLlm\Contracts\Metering;

use ControLlm\Domain\Dto\Metering\AttemptBinding;
use ControLlm\Domain\Dto\Metering\ModelSpec;
use ControLlm\Domain\Dto\Metering\NormalizedUsage;
use ControLlm\Domain\Dto\Metering\UsageReceipt;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Provider usage normalizer translating raw wire payloads into canonical {@see NormalizedUsage} and {@see UsageReceipt}.
 */
#[Spi(kind: SpiKind::Implement, since: '1.3')]
interface UsageNormalizer
{
    public function supports(string $provider): bool;

    /** @param array<string, mixed> $rawPayload */
    public function normalize(string $model, array $rawPayload, bool $confirmed = true): NormalizedUsage;

    /** @param array<string, mixed>|string $rawPayload */
    public function normalizeReceipt(array|string $rawPayload, ModelSpec $spec, AttemptBinding $binding): UsageReceipt;
}
