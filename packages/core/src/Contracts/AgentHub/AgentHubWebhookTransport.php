<?php

declare(strict_types=1);

namespace ControLlm\Contracts\AgentHub;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface AgentHubWebhookTransport
{
    /** @return array{status: int, body: string} */
    public function registerWebhook(string $connectionId, string $webhookUrl, string $secret): array;
}
