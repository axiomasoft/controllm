<?php

declare(strict_types=1);

namespace ControLlm\TarifflerBridge\Laravel;

use ControLlm\TarifflerBridge\Coordination\MeteredUsageCoordinator;
use ControLlm\TarifflerBridge\Plugins\ControLlmTarifflerPlugin;
use Illuminate\Support\ServiceProvider;
use Override;
use Packman\Attributes\Internal;
use Packman\Plugins\Contracts\Registry\PluginInspector;
use Packman\Plugins\Laravel\ExtensionRegistrar;
use Packman\Plugins\Laravel\PluginsServiceProvider;

/**
 * Laravel service provider for `axiomasoft/controllm-tariffler-bridge`.
 *
 * @internal
 */
#[Internal]
final class ControLlmTarifflerBridgeServiceProvider extends ServiceProvider
{
    #[Override]
    public function register(): void
    {
        if (! $this->app->bound(PluginInspector::class)) {
            $this->app->register(PluginsServiceProvider::class);
        }

        ExtensionRegistrar::builtInFor($this->app, ControLlmTarifflerPlugin::class);
        $this->app->bindIf(ControLlmTarifflerPlugin::class, static fn (): ControLlmTarifflerPlugin => new ControLlmTarifflerPlugin);
        $this->app->scoped(MeteredUsageCoordinator::class);
    }
}
