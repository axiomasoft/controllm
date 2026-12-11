<?php

declare(strict_types=1);

namespace ControLlm\Infrastructure\Prompts;

use ControLlm\Contracts\Prompts\DocumentScope;
use ControLlm\Contracts\Prompts\PromptStep;
use Override;
use Packman\Attributes\Internal;

/**
 * Config-backed prompt composition step descriptor.
 *
 * @internal
 */
#[Internal]
final readonly class ConfigPromptStep implements PromptStep
{
    /** @param list<PromptStep> $chain */
    public function __construct(
        public string $value,
        private DocumentScope $scope,
        private array $chain = [],
    ) {}

    #[Override]
    public function compositionChain(): array
    {
        return $this->chain === [] ? [$this] : $this->chain;
    }

    #[Override]
    public function documentTypeScope(): DocumentScope
    {
        return $this->scope;
    }
}
