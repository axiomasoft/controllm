<?php

declare(strict_types=1);

namespace ControLlm\Contracts\Providers;

use ControLlm\Domain\Dto\Cache\ContextCacheAsset;
use ControLlm\Domain\Dto\Cache\ContextCacheKey;
use ControLlm\Domain\Dto\Cache\FileAssetKey;
use ControLlm\Domain\Dto\Cache\ProviderFileAsset;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface AssetStorageClient
{
    public function providerKey(): string;

    public function supportsFileUpload(): bool;

    public function supportsContextCache(): bool;

    public function lookupFile(FileAssetKey $key): ?ProviderFileAsset;

    public function lookupCache(ContextCacheKey $key): ?ContextCacheAsset;
}
