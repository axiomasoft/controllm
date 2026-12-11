<?php

declare(strict_types=1);

namespace ControLlm\Application\Prompts;

use ControLlm\Contracts\Prompts\PromptScopeRegistry;
use ControLlm\Domain\Enums\DocumentTypeScope;
use Illuminate\Support\Collection;
use Packman\Attributes\Api;
use RuntimeException;

/**
 * Sole reader and front-matter validator for git-versioned prompt canon markdown files.
 */
#[Api(since: '1.0')]
final readonly class PromptCanonReader
{
    /**
     * Canon root globs relative to the resources base directory: `false` = core cross-scope, `true` = scoped domain root.
     *
     * @var array<string, bool>
     */
    private const array ROOT_GLOBS = [
        'ai/prompts/*/*.md' => false,
        '*/ai/prompts/*/*.md' => true,
    ];

    public function __construct(
        private PromptScopeRegistry $registry,
        private ?string $resourcesPath = null,
    ) {}

    /**
     * @return Collection<int, array{scope_key: string, key: string, step: string, content: string, version: int, priority: int, is_active: bool}>
     */
    public function read(): Collection
    {
        return collect($this->discoverPaths())
            ->map(fn (array $entry): array => $this->parseFile($entry['path'], $entry['is_domain_root']));
    }

    public function findPathByKey(string $key): ?string
    {
        $paths = [];
        foreach ($this->discoverPaths() as $entry) {
            if ($this->parseFile($entry['path'], $entry['is_domain_root'])['key'] === $key) {
                $paths[] = $entry['path'];
            }
        }
        if (count($paths) > 1) {
            throw new RuntimeException("Prompt key '{$key}' appears multiple times across canon roots: ".implode(', ', $paths));
        }

        return $paths[0] ?? null;
    }

    /**
     * @return list<array{path: string, is_domain_root: bool}>
     */
    private function discoverPaths(): array
    {
        $basePath = $this->resolveResourcesPath();
        if ($basePath === null) {
            return [];
        }

        $entries = [];
        $trimmedBase = rtrim($basePath, DIRECTORY_SEPARATOR);

        foreach (self::ROOT_GLOBS as $pattern => $isDomainRoot) {
            $globPaths = glob($trimmedBase.DIRECTORY_SEPARATOR.$pattern);
            foreach ($globPaths === false ? [] : $globPaths as $path) {
                $entries[] = ['path' => $path, 'is_domain_root' => $isDomainRoot];
            }
        }

        usort($entries, static fn (array $a, array $b): int => $a['path'] <=> $b['path']);

        return $entries;
    }

    private function resolveResourcesPath(): ?string
    {
        if ($this->resourcesPath !== null && $this->resourcesPath !== '') {
            return $this->resourcesPath;
        }

        if (function_exists('resource_path')) {
            return resource_path();
        }

        return null;
    }

    /**
     * @return array{scope_key: string, key: string, step: string, content: string, version: int, priority: int, is_active: bool}
     */
    private function parseFile(string $path, bool $isDomainRoot): array
    {
        $raw = file_get_contents($path);

        if ($raw === false) {
            throw new RuntimeException("Unable to read prompt file: {$path}");
        }

        if (preg_match('/\A---\n(?<front>.*?)\n---\n+(?<content>.*)\z/s', $raw, $matches) !== 1) {
            throw new RuntimeException("Prompt file missing front-matter (---...---): {$path}");
        }

        $front = [];
        $frontLines = preg_split('/\n/', trim($matches['front']));

        foreach ($frontLines === false ? [] : $frontLines as $line) {
            if (! str_contains($line, ':')) {
                continue;
            }

            [$name, $value] = explode(':', $line, 2);
            $front[trim($name)] = trim($value);
        }

        $scopeValue = $front['scope_key'] ?? $front['document_type'] ?? null;
        if (! is_string($scopeValue) || $scopeValue === '') {
            throw new RuntimeException("Prompt file missing required front-matter field 'scope_key' (or 'document_type'): {$path}");
        }

        foreach (['key', 'step', 'version', 'priority', 'is_active'] as $required) {
            if (! array_key_exists($required, $front)) {
                throw new RuntimeException("Prompt file missing required front-matter field '{$required}': {$path}");
            }
        }

        $scope = $this->registry->documentType($scopeValue);

        if ($isDomainRoot && $scope->key() === DocumentTypeScope::Any->key()) {
            throw new RuntimeException("Cross-scope prompt (scope_key=any) must reside in the core canon root: {$path}");
        }

        if (! $isDomainRoot && $scope->key() !== DocumentTypeScope::Any->key()) {
            throw new RuntimeException("Scoped prompt with scope_key '{$scopeValue}' must reside in a domain canon root: {$path}");
        }

        $this->registry->promptStepFor($scope, $front['step']);

        $content = trim($matches['content']);

        if ($content === '') {
            throw new RuntimeException("Prompt file has empty body content after front-matter: {$path}");
        }

        return [
            'scope_key' => $scopeValue,
            'key' => $front['key'],
            'step' => $front['step'],
            'content' => $content,
            'version' => (int) $front['version'],
            'priority' => (int) $front['priority'],
            'is_active' => filter_var($front['is_active'], FILTER_VALIDATE_BOOLEAN),
        ];
    }
}
