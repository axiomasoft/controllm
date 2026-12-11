<?php

declare(strict_types=1);

namespace ControLlm\Core\Tests\Unit;

use ControLlm\Laravel\ControLlmServiceProvider;
use ControLlm\Plugins\ControLlmCorePlugin;
use Packman\PackmanServiceProvider;
use Packman\Panels\Laravel\PanelsServiceProvider;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use Packman\Schema\Laravel\SchemaServiceProvider;
use Packman\Testkit\Concerns\Conformance\PluginContractTests;
use Packman\Testkit\PackageTestCase;

final class ControLlmCorePluginConformanceTest extends PackageTestCase
{
    use PluginContractTests;

    protected function pluginUnderTest(): ExtensionPlugin
    {
        return new ControLlmCorePlugin;
    }

    /** @return list<class-string> */
    protected function getPackageProviders($app): array
    {
        return [
            PackmanServiceProvider::class,
            SchemaServiceProvider::class,
            PluginsServiceProvider::class,
            PanelsServiceProvider::class,
            ControLlmServiceProvider::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('database.default', 'pgsql');
    }
}
