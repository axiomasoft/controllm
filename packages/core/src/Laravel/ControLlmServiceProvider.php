<?php

declare(strict_types=1);

namespace ControLlm\Laravel;

use ControLlm\Laravel\Registrars\ControLlmAgentHubRegistrar;
use ControLlm\Laravel\Registrars\ControLlmCatalogRegistrar;
use ControLlm\Laravel\Registrars\ControLlmExecutionRegistrar;
use ControLlm\Laravel\Registrars\ControLlmRoutingRegistrar;
use ControLlm\Plugins\ControLlmCorePlugin;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Override;
use Packman\Attributes\Api;
use Packman\Foundation\Concerns\RegistersPackageRegistrars;
use Packman\Foundation\Contracts\PackageRegistrar;
use Packman\Plugins\Contracts\Registry\PluginInspector;
use Packman\Plugins\Laravel\ExtensionRegistrar;
use Packman\Plugins\Laravel\PluginsServiceProvider;

/**
 * Registers ControLlm's core plugin, catalog, execution, routing, and AgentHub registrars.
 */
#[Api(since: '1.0')]
final class ControLlmServiceProvider extends ServiceProvider
{
    use RegistersPackageRegistrars {
        register as protected registerRegistrars;
        boot as protected bootRegistrars;
    }

    /** @var list<class-string<PackageRegistrar>> */
    protected const array REGISTRARS = [
        ControLlmCatalogRegistrar::class,
        ControLlmExecutionRegistrar::class,
        ControLlmRoutingRegistrar::class,
        ControLlmAgentHubRegistrar::class,
    ];

    #[Override]
    public function register(): void
    {
        if (! $this->app->bound(PluginInspector::class)) {
            $this->app->register(PluginsServiceProvider::class);
        }

        ExtensionRegistrar::builtInFor($this->app, ControLlmCorePlugin::class);
        $this->app->bindIf(
            ControLlmCorePlugin::class,
            static fn (Application $app): ControLlmCorePlugin => new ControLlmCorePlugin(TablePrefixResolver::forApplication($app)),
        );
    }

    public function boot(): void
    {
        if ($this->app->make(PluginInspector::class)->facetsOf('axiomasoft.controllm') === null
            || $this->app->bound(self::class.'.activated')) {
            return;
        }

        $this->app->instance(self::class.'.activated', true);
        $this->registerRegistrars();
        $this->bootRegistrars();

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../../config/controllm.php' => $this->app->configPath('controllm.php'),
            ], 'controllm-config');
        }
    }
}
