<?php

declare(strict_types=1);

namespace ControLlm\Contracts\Execution;

use ControLlm\Domain\Dto\Requests\ProviderErrorClassification;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Optional capability implemented by receipt policies that classify HTTP provider errors for failover.
 */
#[Spi(kind: SpiKind::Implement, since: '1.1')]
interface HttpErrorClassifier
{
    /**
     * @param  array<string, string|list<string>>  $headers
     */
    public function classifyHttpError(
        int $httpStatus,
        string $body,
        array $headers = [],
        ?int $nowUnix = null,
    ): ProviderErrorClassification;
}
