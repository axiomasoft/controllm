<?php

declare(strict_types=1);

namespace ControLlm\Infrastructure\Prompts;

use ControLlm\Contracts\Prompts\DocumentScope;
use Override;
use Packman\Attributes\Internal;

/**
 * Config-backed document scope descriptor.
 *
 * @internal
 */
#[Internal]
final readonly class ConfigDocumentScope implements DocumentScope
{
    public function __construct(
        private string $scopeKey,
    ) {}

    #[Override]
    public function key(): string
    {
        return $this->scopeKey;
    }
}
