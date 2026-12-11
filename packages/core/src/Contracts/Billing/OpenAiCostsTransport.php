<?php

declare(strict_types=1);

namespace ControLlm\Contracts\Billing;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use SensitiveParameter;

/**
 * Port for executing OpenAI Organization Admin Costs GET requests through owned outbound transport.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface OpenAiCostsTransport
{
    /**
     * @return array{status: int, body: string}
     */
    public function get(string $origin, string $url, #[SensitiveParameter] string $adminKey, int $timeoutSeconds): array;
}
