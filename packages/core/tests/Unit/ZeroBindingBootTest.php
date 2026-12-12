<?php

declare(strict_types=1);

namespace ControLlm\Core\Tests\Unit;

use ControLlm\Application\Execution\AssetRecoveryPolicy;
use ControLlm\Application\Validation\SemanticValidator;
use ControLlm\Contracts\Execution\AssetReceiptPolicy;
use ControLlm\Contracts\Execution\AsyncReceiptPolicy;
use ControLlm\Contracts\Execution\HeaderAwareReceiptPolicy;
use ControLlm\Contracts\Execution\HttpErrorClassifier;
use ControLlm\Contracts\Execution\ReceiptPolicy;
use ControLlm\Contracts\Prompts\DocumentScope;
use ControLlm\Contracts\Prompts\LlmPurpose;
use ControLlm\Contracts\Prompts\PromptContextProvider;
use ControLlm\Contracts\Prompts\PromptStep;
use ControLlm\Contracts\Providers\AssetStorageClient;
use ControLlm\Contracts\Providers\BillingSyncAdapter;
use ControLlm\Contracts\Providers\ExternalProviderDriver;
use ControLlm\Contracts\Providers\ProviderDriver;
use ControLlm\Contracts\Providers\ProviderWireCodec;
use ControLlm\Contracts\Routing\PurposeAliasResolver;
use ControLlm\Contracts\Routing\TargetEligibilityRule;
use ControLlm\Contracts\Routing\TargetScoringRule;
use ControLlm\Contracts\Transport\PreparedTransport;
use ControLlm\Contracts\Validation\StructurallyValidatable;
use ControLlm\Laravel\ControLlmServiceProvider;
use ControLlm\Panels\ControLlmPanelProvider;
use Illuminate\Contracts\Console\Kernel;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Context\Contracts\ContextScopeInterface;
use Packman\PackmanServiceProvider;
use Packman\Panels\Data\Panel\PanelContext;
use Packman\Panels\Data\Panel\PanelReference;
use Packman\Panels\Laravel\PanelsServiceProvider;
use Packman\Plugins\Contracts\Registry\PluginInspector;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use Packman\Schema\Laravel\SchemaServiceProvider;
use Packman\Testkit\PackageTestCase;
use ReflectionClass;

abstract class ZeroBindingBootTestCase extends PackageTestCase
{
    protected bool $disableControLlm = false;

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
        if ($this->disableControLlm) {
            $app['config']->set('packman.disabled_plugins', ['axiomasoft.controllm']);
        }
    }
}

uses(ZeroBindingBootTestCase::class);

it('resolves every non-slot Implement-SPI capability in php-api.json with zero host bindings', function (): void {
    $manifestPath = dirname(__DIR__, 2).'/resources/contracts/php-api.json';
    $raw = file_get_contents($manifestPath);
    expect($raw)->toBeString();

    $decoded = json_decode((string) $raw, associative: true, flags: JSON_THROW_ON_ERROR);
    expect($decoded)->toBeArray()->and($decoded['symbols'] ?? null)->toBeArray();

    // Slots (0 contributions valid) + value/DTO/per-provider/transient interfaces not resolved as singleton capabilities.
    $nonCapabilityInterfaces = [
        TargetEligibilityRule::class,
        TargetScoringRule::class,
        PurposeAliasResolver::class,
        PromptContextProvider::class,
        ProviderDriver::class,
        BillingSyncAdapter::class,
        DocumentScope::class,
        LlmPurpose::class,
        PromptStep::class,
        StructurallyValidatable::class,
        ReceiptPolicy::class,
        HeaderAwareReceiptPolicy::class,
        HttpErrorClassifier::class,
        AsyncReceiptPolicy::class,
        AssetReceiptPolicy::class,
        AssetRecoveryPolicy::class,
        ProviderWireCodec::class,
        ExternalProviderDriver::class,
        AssetStorageClient::class,
        PreparedTransport::class,
        SemanticValidator::class,
    ];

    $resolvedCount = 0;

    foreach (array_keys($decoded['symbols']) as $fqcn) {
        if (! interface_exists($fqcn)) {
            continue;
        }

        $reflection = new ReflectionClass($fqcn);
        $attrs = $reflection->getAttributes(Spi::class);
        if ($attrs === []) {
            continue;
        }

        /** @var Spi $spi */
        $spi = $attrs[0]->newInstance();
        if ($spi->kind !== SpiKind::Implement) {
            continue;
        }

        if (in_array($fqcn, $nonCapabilityInterfaces, true)) {
            continue;
        }

        $instance = $this->app->make($fqcn);
        expect($instance)->toBeInstanceOf($fqcn);
        $resolvedCount++;
    }

    expect($resolvedCount)->toBeGreaterThanOrEqual(15);
});

it('boots ControLlmPanelProvider fail-closed under default DenyAuthorizer and registers artisan commands', function (): void {
    /** @var ControLlmPanelProvider $panelProvider */
    $panelProvider = $this->app->make(ControLlmPanelProvider::class);
    $descriptor = $panelProvider->descriptor();

    $tenant = new class implements ContextScopeInterface
    {
        public function id(): string
        {
            return 'default';
        }

        public function kind(): string
        {
            return 'tenant';
        }
    };

    $guestAccess = $panelProvider->access(new PanelContext($tenant, 'guest', null), new PanelReference('controllm', 'main', null));
    $userAccess = $panelProvider->access(new PanelContext($tenant, 'user', '42'), new PanelReference('controllm', 'main', null));

    expect($descriptor->key)->toBe('controllm')
        ->and($guestAccess->view)->toBeFalse()
        ->and($guestAccess->reason)->toBe('unauthenticated_actor')
        ->and($userAccess->view)->toBeFalse()
        ->and($userAccess->reason)->toBe('authorization_denied');

    $commands = $this->app->make(Kernel::class)->all();
    expect($commands)->toHaveKeys([
        'llm:reservations:reconcile',
        'llm:billing:sync',
        'llm:caches',
        'llm:cost-report',
        'llm:cost-reconcile',
        'llm:prompts:sync',
    ]);
});

it('skips registrar wiring and commands when axiomasoft.controllm plugin is disabled', function (): void {
    $this->disableControLlm = true;
    $disabledApp = $this->createApplication();

    expect($disabledApp->make(PluginInspector::class)->facetsOf('axiomasoft.controllm'))->toBeNull()
        ->and($disabledApp->make(Kernel::class)->all())->not->toHaveKey('llm:reservations:reconcile');
});
