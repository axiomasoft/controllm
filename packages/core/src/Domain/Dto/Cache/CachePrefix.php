<?php

declare(strict_types=1);

namespace ControLlm\Domain\Dto\Cache;

use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Domain\Dto\Requests\PromptSnapshot;
use InvalidArgumentException;
use Packman\Attributes\Api;

/** The complete immutable prefix; task instructions remain a separate user part. */
#[Api(since: '1.0')]
final readonly class CachePrefix
{
    /** @var non-empty-list<ProviderFileAsset> */
    public array $files;

    /** @param array<array-key, ProviderFileAsset> $files */
    public function __construct(public ContextCacheKey $key, public PromptSnapshot $system, array $files)
    {
        if ($files === [] || ! array_is_list($files)) {
            throw new InvalidArgumentException('Cache prefix requires ordered files.');
        }
        if ($key->systemHash !== $system->hash
            || $key->contentOrderingHash !== self::orderingHash($files)) {
            throw new InvalidArgumentException('Cache prefix identity drift.');
        }
        foreach ($files as $file) {
            $file->key->assertContext($key->context);
        }
        $this->files = $files;
    }

    /** @param list<ProviderFileAsset> $files */
    public static function orderingHash(array $files): string
    {
        return hash('sha256', CanonicalJson::encode(array_map(static fn (ProviderFileAsset $file): array => [$file->key->contentHash, $file->key->mime], $files)));
    }
}
