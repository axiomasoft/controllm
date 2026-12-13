<?php

declare(strict_types=1);

namespace ControLlm\ProxymaBridge\Laravel;

use ControLlm\Contracts\Billing\OpenAiCostsTransport;
use ControLlm\Infrastructure\Transport\DirectOpenAiCostsTransport;
use ControLlm\ProxymaBridge\Billing\ProxymaOpenAiCostsTransport;
use ControLlm\ProxymaBridge\Plugins\ControLlmProxymaPlugin;
use ControLlm\ProxymaBridge\Policy\ProxymaPolicyFilter;
use ControLlm\ProxymaBridge\Proof\ProxymaDispatchProofVerifier;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Override;
use Packman\Attributes\Internal;
use Packman\Plugins\Contracts\Registry\PluginInspector;
use Packman\Plugins\Laravel\ExtensionRegistrar;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use Proxyma\Contracts\Execution\AttemptProofQueries;
use Proxyma\Contracts\Execution\OutboundClient;

/**
 * Laravel service provider for `axiomasoft/controllm-proxyma-bridge`.
 *
 * @internal
 */
#[Internal]
final class ControLlmProxymaBridgeServiceProvider extends ServiceProvider
{
    #[Override]
    public function register(): void
    {
        if (! $this->app->bound(PluginInspector::class)) {
            $this->app->register(PluginsServiceProvider::class);
        }

        ExtensionRegistrar::builtInFor($this->app, ControLlmProxymaPlugin::class);
        $this->app->bindIf(ControLlmProxymaPlugin::class, static fn (): ControLlmProxymaPlugin => new ControLlmProxymaPlugin);
    }

    public function boot(): void
    {
        if ($this->app->make(PluginInspector::class)->facetsOf('axiomasoft.controllm-proxyma') === null
            || $this->app->bound(self::class.'.activated')) {
            return;
        }

        $this->app->instance(self::class.'.activated', true);

        $this->app->singleton(ProxymaPolicyFilter::class);
        $this->app->bindIf(
            ProxymaDispatchProofVerifier::class,
            static fn (Application $app): ProxymaDispatchProofVerifier => new ProxymaDispatchProofVerifier(
                $app->make(AttemptProofQueries::class),
            ),
        );

        if ($this->app->bound(OutboundClient::class)) {
            $factory = static fn (Application $app): OpenAiCostsTransport => new ProxymaOpenAiCostsTransport(
                $app->make(OutboundClient::class),
            );
            $this->app->bindIf(OpenAiCostsTransport::class, $factory);
            $this->app->extend(
                OpenAiCostsTransport::class,
                static fn (mixed $resolved, Application $app): OpenAiCostsTransport => $resolved instanceof DirectOpenAiCostsTransport || ! $resolved instanceof OpenAiCostsTransport
                    ? $factory($app)
                    : $resolved,
            );
        }
    }
}
