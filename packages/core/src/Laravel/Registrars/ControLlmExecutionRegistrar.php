<?php

declare(strict_types=1);

namespace ControLlm\Laravel\Registrars;

use ControLlm\Application\Billing\AccountSpendWindowReader;
use ControLlm\Application\Billing\BudgetGuardPolicy;
use ControLlm\Application\Cache\ProviderAssetManager;
use ControLlm\Application\Execution\ProviderCodecs;
use ControLlm\Application\Execution\ProviderDispatch;
use ControLlm\Application\Execution\ReceiptPolicies;
use ControLlm\Application\Execution\ReceiptStore;
use ControLlm\Application\Execution\RequestLedger;
use ControLlm\Application\Execution\StructuredCallExecutor;
use ControLlm\Application\Prompts\LlmPayloadReader;
use ControLlm\Application\Providers\AgentHubReceiptPolicy;
use ControLlm\Application\Providers\GeminiAssetReceiptPolicy;
use ControLlm\Application\Providers\LlmProviderFactory;
use ControLlm\Application\Providers\OpenAiReceiptPolicy;
use ControLlm\Application\Providers\ProviderDriverRegistry;
use ControLlm\Configuration\AgentHubOptions;
use ControLlm\Configuration\ControLlmOptions;
use ControLlm\Configuration\LocksOptions;
use ControLlm\Configuration\ReceiptsOptions;
use ControLlm\Configuration\WireOptions;
use ControLlm\Contracts\Execution\RetryEligibilityPolicy;
use ControLlm\Contracts\Providers\ProviderDriver;
use ControLlm\Contracts\Security\CredentialResolver;
use ControLlm\Contracts\Settings\RoutingSettingsProvider;
use ControLlm\Contracts\Transport\ProviderSendGate;
use ControLlm\Infrastructure\Repositories\Cache\AssetReadRepository;
use ControLlm\Infrastructure\Repositories\Cache\AssetRepository;
use ControLlm\Infrastructure\Repositories\Request\CallScopeRepository;
use ControLlm\Infrastructure\Repositories\Request\FinancialReservationRepository;
use ControLlm\Infrastructure\Repositories\Request\RequestRepository;
use ControLlm\Infrastructure\Transport\DirectHttpTransport;
use ControLlm\Infrastructure\Transport\DirectSendGate;
use ControLlm\Infrastructure\Transport\ProviderEndpointPolicy;
use Illuminate\Contracts\Filesystem\Factory as FilesystemFactory;
use Illuminate\Contracts\Foundation\Application;
use Override;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Foundation\Concerns\RegistersNothingOnBoot;
use Packman\Foundation\Contracts\PackageRegistrar;
use Packman\Plugins\Contracts\Contributions\Extensions;

/**
 * Registers ControLlm financial ledger, receipt store, provider drivers, codecs, assets, and direct transport gates.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class ControLlmExecutionRegistrar implements PackageRegistrar
{
    use RegistersNothingOnBoot;

    #[Override]
    public function register(Application $app): void
    {
        $app->bind(CallScopeRepository::class, static fn (Application $app): CallScopeRepository => new CallScopeRepository(
            $app->make(ControLlmOptions::class),
        ));

        $app->bind(FinancialReservationRepository::class, static fn (Application $app): FinancialReservationRepository => new FinancialReservationRepository(
            options: $app->make(ControLlmOptions::class),
            settings: $app->make(RoutingSettingsProvider::class),
            budgetPolicy: $app->make(BudgetGuardPolicy::class),
        ));

        $app->singleton(ReceiptPolicies::class, static function (Application $app): ReceiptPolicies {
            $logger = ControLlmCatalogRegistrar::resolveLogger($app);
            $options = $app->make(ControLlmOptions::class);
            $policies = new ReceiptPolicies;
            $policies->register('openai', new OpenAiReceiptPolicy($logger));
            $policies->register('openai_compatible', new OpenAiReceiptPolicy($logger));
            $policies->register('gemini', new GeminiAssetReceiptPolicy($logger));
            $policies->register('agenthub', new AgentHubReceiptPolicy(options: $options));

            return $policies;
        });

        $app->singleton(ProviderCodecs::class, static fn (Application $app): ProviderCodecs => ProviderCodecs::default(
            $app->make(WireOptions::class),
        ));

        $app->bind(RequestRepository::class, static fn (Application $app): RequestRepository => new RequestRepository(
            finance: $app->make(FinancialReservationRepository::class),
            options: $app->make(ControLlmOptions::class),
            receiptsOptions: $app->make(ReceiptsOptions::class),
            locksOptions: $app->make(LocksOptions::class),
            settings: $app->make(RoutingSettingsProvider::class),
            spendReader: $app->make(AccountSpendWindowReader::class),
            callScopes: $app->make(CallScopeRepository::class),
            codecs: $app->make(ProviderCodecs::class),
            logger: ControLlmCatalogRegistrar::resolveLogger($app),
            budgetPolicy: $app->make(BudgetGuardPolicy::class),
            retryPolicy: $app->make(RetryEligibilityPolicy::class),
        ));

        $app->bind(ReceiptStore::class, static fn (Application $app): ReceiptStore => new ReceiptStore(
            policies: $app->make(ReceiptPolicies::class),
            options: $app->make(ReceiptsOptions::class),
            coreOptions: $app->make(ControLlmOptions::class),
            filesystem: $app->bound(FilesystemFactory::class) ? $app->make(FilesystemFactory::class) : null,
        ));

        $app->bind(RequestLedger::class, static fn (Application $app): RequestLedger => new RequestLedger(
            requests: $app->make(RequestRepository::class),
            receipts: $app->make(ReceiptStore::class),
            options: $app->make(ControLlmOptions::class),
        ));

        $app->bind(AssetReadRepository::class, static fn (Application $app): AssetReadRepository => new AssetReadRepository(
            $app->make(ControLlmOptions::class),
        ));
        $app->bind(AssetRepository::class, static fn (Application $app): AssetRepository => new AssetRepository(
            $app->make(RequestRepository::class),
            $app->make(ControLlmOptions::class),
        ));
        $app->bind(ProviderAssetManager::class, static fn (Application $app): ProviderAssetManager => new ProviderAssetManager(
            assets: $app->make(AssetRepository::class),
            requests: $app->make(RequestRepository::class),
            policies: $app->make(ReceiptPolicies::class),
            options: $app->make(ControLlmOptions::class),
        ));

        $app->singleton(ProviderDriverRegistry::class, static function (Application $app): ProviderDriverRegistry {
            $drivers = $app->bound(Extensions::class)
                ? $app->make(Extensions::class)->resolve(ProviderDriver::class)
                : [];

            return new ProviderDriverRegistry(
                wireOptions: $app->make(WireOptions::class),
                agentHubOptions: $app->make(AgentHubOptions::class),
                options: $app->make(ControLlmOptions::class),
                drivers: $drivers,
                logger: ControLlmCatalogRegistrar::resolveLogger($app),
            );
        });

        $app->bind(LlmProviderFactory::class, static fn (Application $app): LlmProviderFactory => new LlmProviderFactory(
            endpointPolicy: $app->make(ProviderEndpointPolicy::class),
            agentHubOptions: $app->make(AgentHubOptions::class),
        ));

        $app->bind(DirectHttpTransport::class, static fn (Application $app): DirectHttpTransport => new DirectHttpTransport(
            wireOptions: $app->make(WireOptions::class),
            endpointPolicy: $app->make(ProviderEndpointPolicy::class),
        ));
        $app->bindIf(ProviderSendGate::class, static fn (Application $app): ProviderSendGate => new DirectSendGate(
            requests: $app->make(RequestRepository::class),
            credentials: $app->make(CredentialResolver::class),
            http: $app->make(DirectHttpTransport::class),
            options: $app->make(ControLlmOptions::class),
        ));

        $app->bind(ProviderDispatch::class, static fn (Application $app): ProviderDispatch => new ProviderDispatch(
            requests: $app->make(RequestRepository::class),
            options: $app->make(ControLlmOptions::class),
        ));
        $app->bind(StructuredCallExecutor::class, static fn (Application $app): StructuredCallExecutor => new StructuredCallExecutor(
            ledger: $app->make(RequestLedger::class),
            requests: $app->make(RequestRepository::class),
            assets: $app->make(ProviderAssetManager::class),
            codecs: $app->make(ProviderCodecs::class),
            logger: ControLlmCatalogRegistrar::resolveLogger($app),
            options: $app->make(ControLlmOptions::class),
        ));
        $app->bind(LlmPayloadReader::class, static fn (Application $app): LlmPayloadReader => new LlmPayloadReader(
            requests: $app->make(RequestRepository::class),
            receipts: $app->make(ReceiptStore::class),
        ));
    }
}
