<?php

declare(strict_types=1);

namespace ControLlm\Domain\Enums;

use ControLlm\Contracts\Prompts\DocumentScope;
use Override;
use Packman\Attributes\Api;

/**
 * Cross-scope sentinel (`any`) for routing policies and prompts.
 */
#[Api(since: '1.0')]
enum DocumentTypeScope: string implements DocumentScope
{
    case Any = 'any';

    #[Override]
    public function key(): string
    {
        return $this->value;
    }
}
