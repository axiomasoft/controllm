<?php

declare(strict_types=1);

namespace ControLlm\Laravel\Registrars;

use ControLlm\Application\Actions\ActivateLlmAccountAction;
use ControLlm\Application\Actions\RecordAccountTopUpAction;
use ControLlm\Application\Billing\AccountSpendWindowReader;
use ControLlm\Application\Billing\BillingExportCsvReader;
use ControLlm\Application\Billing\BillingReconciler;
use ControLlm\Application\Billing\BudgetGuardPolicy;
use ControLlm\Application\Billing\LlmSpendReporter;
use ControLlm\Application\Billing\OpenAiCostsClient;
use ControLlm\Application\Billing\ProviderBillingSyncService;
use ControLlm\Application\Billing\TrackingUsageSource;
use ControLlm\Application\Prompts\PromptCanonReader;
use ControLlm\Application\Prompts\PromptCanonSynchronizer;
use ControLlm\Application\Prompts\PromptComposer;
use ControLlm\Application\Schema\CanonicalSchemaValidator;
use ControLlm\Application\Schema\JsonSchemaGenerator;
use ControLlm\Application\Schema\OpenAiStrictSchemaCompiler;
use ControLlm\Application\Schema\ProviderSchemaCompiler;
use ControLlm\Application\Validation\StructuredTaskValidator;
use ControLlm\Configuration\AgentHubOptions;
use ControLlm\Configuration\BillingOptions;
use ControLlm\Configuration\ControLlmOptions;
use ControLlm\Configuration\LocksOptions;
use ControLlm\Configuration\LoggingOptions;
use ControLlm\Configuration\ReceiptsOptions;
use ControLlm\Configuration\RoutingOptions;
use ControLlm\Configuration\WireOptions;
use ControLlm\Contracts\Authorization\Authorizer;
use ControLlm\Contracts\Authorization\TenantContextResolver;
use ControLlm\Contracts\Billing\OpenAiCostsTransport;
use ControLlm\Contracts\Billing\SpendScopeResolver;
use ControLlm\Contracts\Billing\UsageSource;
use ControLlm\Contracts\Events\LlmAlertNotifier;
use ControLlm\Contracts\Events\LlmIncidentGateway;
use ControLlm\Contracts\Prompts\PromptContextProvider;
use ControLlm\Contracts\Prompts\PromptScopeRegistry;
use ControLlm\Contracts\Prompts\ReusableCorrectionProvider;
use ControLlm\Contracts\Security\CredentialResolver;
use ControLlm\Contracts\Security\SecretRedactor;
use ControLlm\Contracts\Settings\RoutingSettingsProvider;
use ControLlm\Diagnostics\ControLlmDoctorCheck;
use ControLlm\Infrastructure\Billing\NullSpendScopeResolver;
use ControLlm\Infrastructure\Config\ConfigCredentialResolver;
use ControLlm\Infrastructure\Config\ConfigRoutingSettingsProvider;
use ControLlm\Infrastructure\Events\NullLlmIncidentGateway;
use ControLlm\Infrastructure\Events\PsrLogLlmAlertNotifier;
use ControLlm\Infrastructure\Prompts\ConfigPromptScopeRegistry;
use ControLlm\Infrastructure\Prompts\NullReusableCorrectionProvider;
use ControLlm\Infrastructure\Repositories\Catalog\ExecutionTargetRepository;
use ControLlm\Infrastructure\Repositories\Catalog\LlmAccountRepository;
use ControLlm\Infrastructure\Repositories\LlmCallReadRepository;
use ControLlm\Infrastructure\Repositories\LlmProviderReadRepository;
use ControLlm\Infrastructure\Repositories\PromptReadRepository;
use ControLlm\Infrastructure\Repositories\PromptStoreRepository;
use ControLlm\Infrastructure\Security\DefaultSecretRedactor;
use ControLlm\Infrastructure\Security\DenyAuthorizer;
use ControLlm\Infrastructure\Security\SingleTenantContextResolver;
use ControLlm\Infrastructure\Transport\DirectOpenAiCostsTransport;
use ControLlm\Infrastructure\Transport\ProviderEndpointPolicy;
use ControLlm\Laravel\Console\CostReconcileCommand;
use ControLlm\Laravel\Console\CostReportCommand;
use ControLlm\Laravel\Console\PruneCachesCommand;
use ControLlm\Laravel\Console\ReconcileUnknownReservationsCommand;
use ControLlm\Laravel\Console\RegisterAgentHubWebhookCommand;
use ControLlm\Laravel\Console\SyncAgentHubCatalogCommand;
use ControLlm\Laravel\Console\SyncPromptsCommand;
use ControLlm\Laravel\Console\SyncProviderBillingCommand;
use ControLlm\Laravel\TablePrefixResolver;
use Illuminate\Console\Events\ArtisanStarting;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use Illuminate\Log\LogManager;
use Override;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Config\Laravel\ConfigSectionRegistration;
use Packman\Foundation\Contracts\PackageRegistrar;
use Packman\Plugins\Contracts\Contributions\Extensions;
use Psr\Log\LoggerInterface;

/**
 * Registers ControLlm options, diagnostics, security/event/prompt defaults, catalog/billing services, and Artisan commands.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class ControLlmCatalogRegistrar implements PackageRegistrar
{
    #[Override]
    public function register(Application $app): void
    {
        TablePrefixResolver::register($app);
        ConfigSectionRegistration::own($app, 'controllm', static function (array $section): void {
            ControLlmOptions::fromArray($section, 'controllm');
        });

        $app->bind(AgentHubOptions::class, static fn (Application $app): AgentHubOptions => $app->make(ControLlmOptions::class)->agenthub);
        $app->bind(BillingOptions::class, static fn (Application $app): BillingOptions => $app->make(ControLlmOptions::class)->billing);
        $app->bind(LocksOptions::class, static fn (Application $app): LocksOptions => $app->make(ControLlmOptions::class)->locks);
        $app->bind(LoggingOptions::class, static fn (Application $app): LoggingOptions => $app->make(ControLlmOptions::class)->logging);
        $app->bind(ReceiptsOptions::class, static fn (Application $app): ReceiptsOptions => $app->make(ControLlmOptions::class)->receipts);
        $app->bind(RoutingOptions::class, static fn (Application $app): RoutingOptions => $app->make(ControLlmOptions::class)->routing);
        $app->bind(WireOptions::class, static fn (Application $app): WireOptions => $app->make(ControLlmOptions::class)->wire);

        $app->singleton(ControLlmDoctorCheck::class, static fn (Application $app): ControLlmDoctorCheck => new ControLlmDoctorCheck(
            config: $app->bound(Repository::class) ? $app->make(Repository::class) : null,
            db: $app->bound(DatabaseManager::class) ? $app->make(DatabaseManager::class) : ($app->bound('db') ? $app->make('db') : null),
            optionsResolver: static fn (): ControLlmOptions => $app->make(ControLlmOptions::class),
        ));

        $app->bindIf(Authorizer::class, DenyAuthorizer::class);
        $app->bindIf(TenantContextResolver::class, SingleTenantContextResolver::class);
        $app->bindIf(SecretRedactor::class, DefaultSecretRedactor::class);
        $app->bindIf(CredentialResolver::class, static fn (Application $app): CredentialResolver => new ConfigCredentialResolver(
            options: $app->make(ControLlmOptions::class),
            config: $app->bound(Repository::class) ? $app->make(Repository::class) : null,
        ));
        $app->bindIf(RoutingSettingsProvider::class, static fn (Application $app): RoutingSettingsProvider => new ConfigRoutingSettingsProvider(
            options: $app->make(ControLlmOptions::class),
            config: $app->bound(Repository::class) ? $app->make(Repository::class) : null,
        ));
        $app->bindIf(LlmAlertNotifier::class, static fn (Application $app): LlmAlertNotifier => new PsrLogLlmAlertNotifier(
            self::resolveLogger($app),
        ));
        $app->bindIf(LlmIncidentGateway::class, NullLlmIncidentGateway::class);
        $app->bindIf(SpendScopeResolver::class, NullSpendScopeResolver::class);
        $app->bindIf(UsageSource::class, TrackingUsageSource::class);
        $app->bindIf(OpenAiCostsTransport::class, static fn (Application $app): OpenAiCostsTransport => new DirectOpenAiCostsTransport(
            wireOptions: $app->make(WireOptions::class),
            endpointPolicy: $app->make(ProviderEndpointPolicy::class),
        ));
        $app->bindIf(PromptScopeRegistry::class, static function (Application $app): PromptScopeRegistry {
            $scopes = $app->bound(Repository::class)
                ? $app->make(Repository::class)->get('controllm_prompts.scopes', [])
                : [];
            $normalized = [];
            if (is_array($scopes)) {
                foreach ($scopes as $scopeKey => $steps) {
                    if (is_string($scopeKey) && is_array($steps)) {
                        $normalized[$scopeKey] = array_values(array_filter($steps, is_string(...)));
                    }
                }
            }

            return new ConfigPromptScopeRegistry($normalized);
        });
        $app->bindIf(ReusableCorrectionProvider::class, NullReusableCorrectionProvider::class);

        $app->bind(ProviderEndpointPolicy::class, static fn (Application $app): ProviderEndpointPolicy => new ProviderEndpointPolicy(
            $app->make(WireOptions::class),
        ));
        $app->bind(LlmAccountRepository::class, static fn (Application $app): LlmAccountRepository => new LlmAccountRepository(
            $app->make(ControLlmOptions::class),
        ));
        $app->bind(ExecutionTargetRepository::class, static fn (Application $app): ExecutionTargetRepository => new ExecutionTargetRepository(
            $app->make(ControLlmOptions::class),
            $app->make(AgentHubOptions::class),
        ));
        $app->bind(LlmCallReadRepository::class, static fn (Application $app): LlmCallReadRepository => new LlmCallReadRepository(
            $app->make(ControLlmOptions::class),
            self::appTimezone($app),
        ));
        $app->bind(LlmProviderReadRepository::class, static fn (Application $app): LlmProviderReadRepository => new LlmProviderReadRepository(
            $app->make(ControLlmOptions::class),
        ));
        $app->bind(PromptReadRepository::class, static fn (Application $app): PromptReadRepository => new PromptReadRepository(
            $app->make(ControLlmOptions::class),
        ));
        $app->bind(PromptStoreRepository::class, static fn (Application $app): PromptStoreRepository => new PromptStoreRepository(
            $app->make(ControLlmOptions::class),
        ));

        $app->bind(AccountSpendWindowReader::class, static fn (Application $app): AccountSpendWindowReader => new AccountSpendWindowReader(
            $app->make(ControLlmOptions::class),
        ));
        $app->bind(BudgetGuardPolicy::class, static fn (): BudgetGuardPolicy => new BudgetGuardPolicy);
        $app->bind(TrackingUsageSource::class, static fn (Application $app): TrackingUsageSource => new TrackingUsageSource(
            $app->make(LlmCallReadRepository::class),
        ));
        $app->bind(LlmSpendReporter::class, static fn (Application $app): LlmSpendReporter => new LlmSpendReporter(
            $app->make(UsageSource::class),
        ));
        $app->bind(BillingExportCsvReader::class, static fn (Application $app): BillingExportCsvReader => new BillingExportCsvReader(
            $app->make(BillingOptions::class),
            self::appTimezone($app),
        ));
        $app->bind(BillingReconciler::class, static fn (Application $app): BillingReconciler => new BillingReconciler(
            usageSource: $app->make(UsageSource::class),
            csvReader: $app->make(BillingExportCsvReader::class),
            timezone: self::appTimezone($app),
        ));
        $app->bind(OpenAiCostsClient::class, static fn (Application $app): OpenAiCostsClient => new OpenAiCostsClient(
            transport: $app->make(OpenAiCostsTransport::class),
        ));
        $app->bind(ProviderBillingSyncService::class, static fn (Application $app): ProviderBillingSyncService => new ProviderBillingSyncService(
            openAiCosts: $app->make(OpenAiCostsClient::class),
            accounts: $app->make(LlmAccountRepository::class),
            spendReader: $app->make(AccountSpendWindowReader::class),
            settings: $app->make(RoutingSettingsProvider::class),
            alerts: $app->make(LlmAlertNotifier::class),
            incidents: $app->make(LlmIncidentGateway::class),
            credentials: $app->make(CredentialResolver::class),
            logger: self::resolveLogger($app),
            options: $app->make(ControLlmOptions::class),
            budgetPolicy: $app->make(BudgetGuardPolicy::class),
        ));

        $app->bind(ActivateLlmAccountAction::class, static fn (Application $app): ActivateLlmAccountAction => new ActivateLlmAccountAction(
            $app->make(LlmAccountRepository::class),
            $app->make(LlmIncidentGateway::class),
        ));
        $app->bind(RecordAccountTopUpAction::class, static fn (Application $app): RecordAccountTopUpAction => new RecordAccountTopUpAction(
            $app->make(LlmAlertNotifier::class),
            $app->make(AccountSpendWindowReader::class),
            $app->make(ControLlmOptions::class),
        ));

        $app->bind(PromptCanonReader::class, static fn (Application $app): PromptCanonReader => new PromptCanonReader(
            $app->make(PromptScopeRegistry::class),
        ));
        $app->bind(PromptComposer::class, static function (Application $app): PromptComposer {
            $providers = $app->bound(Extensions::class)
                ? $app->make(Extensions::class)->resolve(PromptContextProvider::class)
                : [];

            return new PromptComposer(
                prompts: $app->make(PromptReadRepository::class),
                contextProviders: $providers,
                corrections: $app->make(ReusableCorrectionProvider::class),
            );
        });
        $app->bind(PromptCanonSynchronizer::class, static fn (Application $app): PromptCanonSynchronizer => new PromptCanonSynchronizer(
            $app->make(PromptCanonReader::class),
            $app->make(PromptStoreRepository::class),
            $app->make(PromptReadRepository::class),
            $app->make(ControLlmOptions::class),
        ));

        $app->bind(CanonicalSchemaValidator::class, static fn (): CanonicalSchemaValidator => new CanonicalSchemaValidator);
        $app->bind(StructuredTaskValidator::class, static fn (Application $app): StructuredTaskValidator => new StructuredTaskValidator(
            $app->make(CanonicalSchemaValidator::class),
        ));
        $app->bind(JsonSchemaGenerator::class, static fn (): JsonSchemaGenerator => new JsonSchemaGenerator);
        $app->bind(OpenAiStrictSchemaCompiler::class, static fn (Application $app): OpenAiStrictSchemaCompiler => new OpenAiStrictSchemaCompiler(
            self::resolveLogger($app),
        ));
        $app->bind(ProviderSchemaCompiler::class, static fn (): ProviderSchemaCompiler => new ProviderSchemaCompiler);
    }

    #[Override]
    public function boot(Application $app): void
    {
        if (! $app->runningInConsole()) {
            return;
        }

        $app->make(Dispatcher::class)->listen(ArtisanStarting::class, static function (ArtisanStarting $event): void {
            $event->artisan->resolveCommands([
                ReconcileUnknownReservationsCommand::class,
                RegisterAgentHubWebhookCommand::class,
                SyncAgentHubCatalogCommand::class,
                SyncProviderBillingCommand::class,
                PruneCachesCommand::class,
                CostReportCommand::class,
                CostReconcileCommand::class,
                SyncPromptsCommand::class,
            ]);
        });
    }

    public static function resolveLogger(Application $app): ?LoggerInterface
    {
        $channel = $app->make(LoggingOptions::class)->channel;
        if ($channel !== null && $channel !== '' && $app->bound(LogManager::class)) {
            return $app->make(LogManager::class)->channel($channel);
        }

        return $app->bound(LoggerInterface::class) ? $app->make(LoggerInterface::class) : null;
    }

    private static function appTimezone(Application $app): string
    {
        if (! $app->bound(Repository::class)) {
            return 'UTC';
        }

        $tz = $app->make(Repository::class)->get('app.timezone');

        return is_string($tz) && $tz !== '' ? $tz : 'UTC';
    }
}
