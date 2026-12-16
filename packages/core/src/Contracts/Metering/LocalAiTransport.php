<?php

declare(strict_types=1);

namespace ControLlm\Contracts\Metering;

use ControLlm\Domain\Dto\Metering\NormalizedUsage;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Localized / air-gapped AI completion transport returning text and normalized usage.
 */
#[Spi(kind: SpiKind::Implement, since: '1.3')]
interface LocalAiTransport
{
    /** @return array{text: string, usage: NormalizedUsage} */
    public function complete(string $prompt, int $maxTokens): array;
}
