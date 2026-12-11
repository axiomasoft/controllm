<?php

declare(strict_types=1);

namespace ControLlm\ProxymaBridge\Plugins;

use Override;
use Packman\Attributes\Api;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest;
use Packman\Plugins\Laravel\PluginRegistrar;

/**
 * Packman integration plugin bridging ControLlm and Proxyma v1.1+.
 */
#[Api(since: '1.0')]
final class ControLlmProxymaPlugin implements ExtensionPlugin
{
    #[Override]
    public function manifest(): PluginManifest
    {
        return new PluginManifest(
            id: 'axiomasoft.controllm-proxyma',
            version: '1.0.0',
            requires: ['axiomasoft.controllm', 'axiomasoft.proxyma'],
            resourceRoot: dirname(__DIR__, 2),
            databases: ['pgsql'],
        );
    }

    #[Override]
    public function register(PluginRegistrar $registrar): void {}
}
