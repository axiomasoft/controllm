<?php

declare(strict_types=1);

namespace ControLlm\Infrastructure\Prompts;

use ControLlm\Contracts\Prompts\DocumentScope;
use ControLlm\Contracts\Prompts\PromptScopeRegistry;
use ControLlm\Contracts\Prompts\PromptStep;
use InvalidArgumentException;
use Override;
use Packman\Attributes\Internal;

/**
 * Config-backed default {@see PromptScopeRegistry} when no host enum registry is bound.
 *
 * @internal
 */
#[Internal]
final readonly class ConfigPromptScopeRegistry implements PromptScopeRegistry
{
    /**
     * @param  array<string, list<string>>  $scopeSteps
     */
    public function __construct(
        private array $scopeSteps = [],
    ) {}

    #[Override]
    public function documentType(string $value): DocumentScope
    {
        $key = trim($value);
        if ($key === '') {
            throw new InvalidArgumentException('Document scope key must be non-empty.');
        }

        if ($this->scopeSteps !== [] && ! array_key_exists($key, $this->scopeSteps)) {
            throw new InvalidArgumentException("Unknown document scope '{$key}'.");
        }

        return new ConfigDocumentScope($key);
    }

    #[Override]
    public function promptStepFor(DocumentScope $documentType, string $value): PromptStep
    {
        $stepKey = trim($value);
        if ($stepKey === '') {
            throw new InvalidArgumentException('Prompt step key must be non-empty.');
        }

        if ($this->scopeSteps !== []) {
            $allowed = $this->scopeSteps[$documentType->key()] ?? [];
            if (! in_array($stepKey, $allowed, true)) {
                throw new InvalidArgumentException(sprintf(
                    'Unknown prompt step "%s" for scope "%s".',
                    $stepKey,
                    $documentType->key(),
                ));
            }
        }

        return new ConfigPromptStep($stepKey, $documentType);
    }

    #[Override]
    public function scopes(): array
    {
        return array_map(
            static fn (string $key): DocumentScope => new ConfigDocumentScope($key),
            array_keys($this->scopeSteps),
        );
    }
}
