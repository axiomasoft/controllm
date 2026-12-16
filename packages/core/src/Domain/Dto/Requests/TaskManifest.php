<?php

declare(strict_types=1);

namespace ControLlm\Domain\Dto\Requests;

use ControLlm\Application\Execution\ProviderGenerationInput;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Contracts\Prompts\LlmPurpose;
use ControLlm\Domain\Dto\Schema\CanonicalSchema;
use InvalidArgumentException;
use Packman\Attributes\Api;
use stdClass;

/** A closed, canonical list sealed before the first operation of an analysis run. */
#[Api(since: '1.0')]
final readonly class TaskManifest
{
    /** @var non-empty-list<TaskSnapshot> */
    public array $tasks;

    public string $json;

    /** @param array<array-key,TaskSnapshot> $tasks */
    public function __construct(array $tasks)
    {
        if (! array_is_list($tasks) || $tasks === [] || count($tasks) > 32) {
            throw new InvalidArgumentException('A task manifest requires a bounded nonempty list.');
        }
        $byPurpose = [];
        foreach ($tasks as $task) {
            $purposeKey = $task->purpose instanceof LlmPurpose ? $task->purpose->value : $task->purpose;
            if (isset($byPurpose[$purposeKey])) {
                throw new InvalidArgumentException('Duplicate task purpose in pinned manifest.');
            }
            $byPurpose[$purposeKey] = $task;
        }
        ksort($byPurpose, SORT_STRING);
        $this->tasks = array_values($byPurpose);
        $this->json = CanonicalJson::encode(['version' => 1, 'tasks' => array_map(static fn (TaskSnapshot $t): array => $t->fields(), $this->tasks)]);
        if (strlen($this->json) > 2_097_152) {
            throw new InvalidArgumentException('Pinned task manifest exceeds its bound.');
        }
    }

    public function task(LlmPurpose|string $purpose): TaskSnapshot
    {
        $needle = $purpose instanceof LlmPurpose ? $purpose->value : $purpose;
        foreach ($this->tasks as $task) {
            $taskPurpose = $task->purpose instanceof LlmPurpose ? $task->purpose->value : $task->purpose;
            if ($taskPurpose === $needle) {
                return $task;
            }
        }
        throw new InvalidArgumentException('Task purpose is not pinned in this analysis recipe.');
    }

    public function matches(ProviderGenerationInput $input): bool
    {
        $inputPurpose = $input->purpose instanceof LlmPurpose ? $input->purpose->value : $input->purpose;
        foreach ($this->tasks as $task) {
            $taskPurpose = $task->purpose instanceof LlmPurpose ? $task->purpose->value : $task->purpose;
            if ($taskPurpose === $inputPurpose) {
                return $task->prompt->hash === $input->system->hash && $task->schema->hash === $input->schema->canonicalHash;
            }
        }

        return false;
    }

    public static function restore(string $json): self
    {
        if (strlen($json) > 2_097_152) {
            throw new InvalidArgumentException('Pinned task manifest exceeds its bound.');
        }
        $value = json_decode($json, depth: 64, flags: JSON_THROW_ON_ERROR);
        if (! $value instanceof stdClass || array_diff(array_keys(get_object_vars($value)), ['version', 'tasks']) !== []
            || ($value->version ?? null) !== 1 || ! is_array($value->tasks ?? null)) {
            throw new InvalidArgumentException('Unknown task manifest codec.');
        }
        $tasks = [];
        foreach ($value->tasks as $entry) {
            if (! $entry instanceof stdClass || ! is_string($entry->purpose ?? null) || ! is_int($entry->contract_version ?? null)
                || ! is_string($entry->prompt_content ?? null) || ! is_int($entry->prompt_version ?? null)
                || ! is_string($entry->prompt_hash ?? null) || ! is_string($entry->schema_hash ?? null) || ! ($entry->schema ?? null) instanceof stdClass) {
                throw new InvalidArgumentException('Invalid pinned task snapshot.');
            }
            if ($entry->purpose === '') {
                throw new InvalidArgumentException('Unknown pinned task purpose.');
            }
            $purpose = $entry->purpose;
            $definition = [];
            foreach (get_object_vars($entry->schema) as $key => $schemaValue) {
                if (! is_string($key)) {
                    throw new InvalidArgumentException('Invalid canonical schema root key.');
                }
                $definition[$key] = $schemaValue;
            }
            $task = new TaskSnapshot($purpose, new PromptSnapshot($entry->prompt_content, $entry->prompt_version),
                new CanonicalSchema($definition), $entry->contract_version);
            if ($task->prompt->hash !== $entry->prompt_hash || $task->schema->hash !== $entry->schema_hash) {
                throw new InvalidArgumentException('Pinned task snapshot hash mismatch.');
            }
            $tasks[] = $task;
        }
        $manifest = new self($tasks);
        if ($manifest->json !== CanonicalJson::encode($value)) {
            throw new InvalidArgumentException('Noncanonical or unrecognized task manifest fields.');
        }

        return $manifest;
    }
}
