<?php

declare(strict_types=1);

namespace ControLlm\Application\Prompts;

use ControLlm\Configuration\ControLlmOptions;
use ControLlm\Infrastructure\Eloquent\Prompt;
use ControLlm\Infrastructure\Repositories\PromptReadRepository;
use ControLlm\Infrastructure\Repositories\PromptStoreRepository;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Packman\Attributes\Api;

/**
 * Synchronizes git-versioned prompt canon files into `{$p}prompts` and detects file/DB drift.
 */
#[Api(since: '1.0')]
final readonly class PromptCanonSynchronizer
{
    public function __construct(
        private PromptCanonReader $reader,
        private PromptStoreRepository $store,
        private PromptReadRepository $read,
        private ControLlmOptions $options = new ControLlmOptions,
    ) {}

    public function sync(): void
    {
        $records = $this->reader->read();
        $db = DB::connection($this->options->connection);

        $db->transaction(function () use ($db, $records): void {
            $db->select('SELECT pg_advisory_xact_lock(hashtext(?))', [$this->options->locks->prefix.':prompt_canon']);
            foreach ($records as $record) {
                $this->store->storeOrUpdate($record);
            }

            $this->deactivateStale($records);
        });
    }

    /**
     * Computes file-to-database prompt drift without writing.
     *
     * @return list<string>
     */
    public function drift(): array
    {
        $records = $this->reader->read();
        $drift = [];

        foreach ($records as $record) {
            $existing = $this->read->findVersion($record['scope_key'], $record['key'], $record['version']);

            if ($existing === null) {
                $drift[] = "new: {$record['scope_key']}/{$record['key']} v{$record['version']} (missing in DB)";

                continue;
            }

            if (! $existing->is_protected) {
                continue;
            }

            $mismatched = $existing->step !== $record['step']
                || $existing->content !== $record['content']
                || $existing->priority !== $record['priority']
                || $existing->is_active !== $record['is_active'];

            if ($mismatched) {
                $drift[] = "modified: {$record['scope_key']}/{$record['key']} v{$record['version']} (file != DB)";
            }
        }

        $latestVersionByPair = $this->latestVersionByPair($records);

        foreach ($this->read->activeProtected() as $prompt) {
            $latest = $latestVersionByPair->get($this->pairKeyOf($prompt));

            if ($latest === null) {
                $drift[] = "removed from canon files, still active in DB: {$prompt->scope_key}/{$prompt->key} v{$prompt->version}";
            } elseif ($prompt->version < $latest) {
                $drift[] = "stale version still active in DB: {$prompt->scope_key}/{$prompt->key} v{$prompt->version} (file v{$latest})";
            } elseif ($prompt->version > $latest) {
                $drift[] = "canon rollback: DB version newer than file: {$prompt->scope_key}/{$prompt->key} v{$prompt->version} (file v{$latest})";
            }
        }

        return $drift;
    }

    /**
     * @param  Collection<int, array{scope_key: string, key: string, step: string, content: string, version: int, priority: int, is_active: bool}>  $records
     */
    private function deactivateStale(Collection $records): void
    {
        $latestVersionByPair = $this->latestVersionByPair($records);

        foreach ($this->read->activeProtected() as $prompt) {
            $latest = $latestVersionByPair->get($this->pairKeyOf($prompt));

            if ($latest === null || $prompt->version !== $latest) {
                $this->store->deactivate($prompt);
            }
        }
    }

    /**
     * @param  Collection<int, array{scope_key: string, key: string, step: string, content: string, version: int, priority: int, is_active: bool}>  $records
     * @return Collection<string, int>
     */
    private function latestVersionByPair(Collection $records): Collection
    {
        return $records
            ->groupBy(static fn (array $record): string => "{$record['scope_key']}\0{$record['key']}")
            ->map(static function (Collection $group): int {
                $version = $group->max('version');

                return is_int($version) || is_float($version) || is_string($version) ? (int) $version : 0;
            });
    }

    private function pairKeyOf(Prompt $prompt): string
    {
        return "{$prompt->scope_key}\0{$prompt->key}";
    }
}
