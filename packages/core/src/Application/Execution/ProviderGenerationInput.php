<?php

declare(strict_types=1);

namespace ControLlm\Application\Execution;

use ControLlm\Contracts\Prompts\LlmPurpose;
use ControLlm\Domain\Dto\Cache\CachePrefix;
use ControLlm\Domain\Dto\Cache\ContextCacheAsset;
use ControLlm\Domain\Dto\Cache\ProviderCapabilities;
use ControLlm\Domain\Dto\Cache\ProviderFileAsset;
use ControLlm\Domain\Dto\Requests\InlineFileAttachment;
use ControLlm\Domain\Dto\Requests\PromptSnapshot;
use ControLlm\Domain\Dto\Schema\ProviderSchema;
use InvalidArgumentException;
use Packman\Attributes\Api;

/**
 * Immutable generation input. Creating files or caches never happens during compilation.
 */
#[Api(since: '1.0')]
final readonly class ProviderGenerationInput
{
    /** @var list<ProviderFileAsset> */
    public array $files;

    /** @var list<InlineFileAttachment> */
    public array $inlineFiles;

    /**
     * @param  array<array-key, ProviderFileAsset>  $files
     * @param  array<array-key, InlineFileAttachment>  $inlineFiles
     */
    public function __construct(
        public PromptSnapshot $system,
        public string $user,
        public ProviderSchema $schema,
        array $files = [],
        public ?ContextCacheAsset $cache = null,
        public ?CachePrefix $prefix = null,
        public ?ProviderCapabilities $capabilities = null,
        public LlmPurpose|string $purpose = 'rows',
        array $inlineFiles = [],
    ) {
        if ($user === '' || strlen($user) > 8_388_608) {
            throw new InvalidArgumentException('Invalid bounded generation input.');
        }
        if (! array_is_list($files) || ! array_is_list($inlineFiles) || ($cache === null) !== ($prefix === null)
            || ($cache !== null && ($prefix === null || $cache->key->hash !== $prefix->key->hash || $prefix->system->hash !== $system->hash || count($prefix->files) !== count($files)))) {
            throw new InvalidArgumentException('Generation prefix identity drift.');
        }
        $this->files = $files;
        $this->inlineFiles = $inlineFiles;
    }
}
