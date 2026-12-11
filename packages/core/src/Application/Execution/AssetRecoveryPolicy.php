<?php

declare(strict_types=1);

namespace ControLlm\Application\Execution;

use ControLlm\Contracts\Execution\AssetReceiptPolicy;
use ControLlm\Domain\Dto\Requests\VerifiedReceipt;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Provider codec for the exact remote resource named by a successful metadata receipt.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface AssetRecoveryPolicy extends AssetReceiptPolicy
{
    public function assetResource(VerifiedReceipt $receipt): string;
}
