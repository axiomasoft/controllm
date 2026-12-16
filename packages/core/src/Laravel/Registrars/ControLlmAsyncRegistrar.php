<?php

declare(strict_types=1);

namespace ControLlm\Laravel\Registrars;

use ControLlm\Configuration\ControLlmOptions;
use ControLlm\Contracts\Async\AsyncOperationWake;
use ControLlm\Contracts\Settings\RoutingSettingsProvider;
use ControLlm\Infrastructure\Async\NullAsyncOperationWake;
use ControLlm\Infrastructure\Repositories\Async\AsyncOperationRepository;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Foundation\Application;
use Override;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Foundation\Concerns\RegistersNothingOnBoot;
use Packman\Foundation\Contracts\PackageRegistrar;

/**
 * Registers neutral async operation ledger and default wake port.
 */
#[Spi(kind: SpiKind::Call, since: '1.1')]
final class ControLlmAsyncRegistrar implements PackageRegistrar
{
    use RegistersNothingOnBoot;

    #[Override]
    public function register(Application $app): void
    {
        $app->bindIf(AsyncOperationWake::class, NullAsyncOperationWake::class);

        $app->bind(AsyncOperationRepository::class, static fn (Application $app): AsyncOperationRepository => new AsyncOperationRepository(
            options: $app->make(ControLlmOptions::class),
            routingSettings: $app->make(RoutingSettingsProvider::class),
            cacheFactory: $app->bound(CacheFactory::class) ? $app->make(CacheFactory::class) : null,
            wake: $app->make(AsyncOperationWake::class),
        ));
    }
}
