<?php

declare(strict_types=1);

namespace ControLlm\TarifflerBridge\Plugins;

use ControLlm\TarifflerBridge\Meters\AiCreditsMeterDefinition;
use Override;
use Packman\Attributes\Api;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest;
use Packman\Plugins\Laravel\PluginRegistrar;
use Tariffler\Quotas\Contracts\MeterDefinition;

/**
 * Packman integration plugin bridging ControLlm metering with Tariffler Quotas.
 */
#[Api(since: '1.3')]
final class ControLlmTarifflerPlugin implements ExtensionPlugin
{
    #[Override]
    public function manifest(): PluginManifest
    {
        return new PluginManifest(
            id: 'axiomasoft.controllm-tariffler',
            version: '1.3.0',
            requires: ['axiomasoft.controllm', 'tariffler.quotas'],
            resourceRoot: dirname(__DIR__, 2),
            databases: ['pgsql'],
        );
    }

    #[Override]
    public function register(PluginRegistrar $registrar): void
    {
        $registrar->contributeSlot(
            MeterDefinition::class,
            'controllm.ai_credits',
            AiCreditsMeterDefinition::class,
            priority: 0,
            key: 'ai.credits',
        );
    }
}
