<?php

declare(strict_types=1);

namespace ControLlm\Infrastructure\Repositories;

use ControLlm\Configuration\ControLlmOptions;
use ControLlm\Infrastructure\Eloquent\Prompt;
use Packman\Attributes\Api;
use RuntimeException;

/**
 * Sole write gateway for runtime prompt canon persistence in `{$p}prompts`.
 */
#[Api(since: '1.0')]
final readonly class PromptStoreRepository
{
    public function __construct(
        private ControLlmOptions $options = new ControLlmOptions,
    ) {}

    /**
     * @param  array{scope_key: string, key: string, step: string, content: string, version: int, priority: int, is_active: bool}  $record
     */
    public function storeOrUpdate(array $record): Prompt
    {
        $query = Prompt::on($this->options->connection);
        $query->getQuery()->lockForUpdate();
        $prompt = $query->firstOrNew([
            'scope_key' => $record['scope_key'],
            'key' => $record['key'],
            'version' => $record['version'],
        ]);

        // Operator-created (non-protected) versions are never overwritten by canon sync.
        if ($prompt->exists && ! $prompt->is_protected) {
            return $prompt;
        }

        $prompt->fill([
            'step' => $record['step'],
            'content' => $record['content'],
            'priority' => $record['priority'],
        ]);
        if ($prompt->exists && $prompt->is_protected && $prompt->isDirty(['step', 'content', 'priority'])) {
            throw new RuntimeException("Protected prompt {$prompt->scope_key}/{$prompt->key} v{$prompt->version} was modified. Increment version in canon.");
        }

        $prompt->fill([
            'is_active' => $record['is_active'],
        ])->forceFill([
            'is_protected' => true,
        ])->save();

        return $prompt;
    }

    public function deactivate(Prompt $prompt): void
    {
        $prompt->update(['is_active' => false]);
    }
}
