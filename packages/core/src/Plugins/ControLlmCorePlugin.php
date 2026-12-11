<?php

declare(strict_types=1);

namespace ControLlm\Plugins;

use ControLlm\Application\Billing\TrackingUsageSource;
use ControLlm\Application\Routing\Policies\DefaultRetryEligibilityPolicy;
use ControLlm\Configuration\ControLlmOptions;
use ControLlm\Contracts\AgentHub\AgentHubCatalogTransport;
use ControLlm\Contracts\AgentHub\AgentHubWebhookTransport;
use ControLlm\Contracts\AgentHub\AsyncOperationWake;
use ControLlm\Contracts\Authorization\Authorizer;
use ControLlm\Contracts\Authorization\TenantContextResolver;
use ControLlm\Contracts\Billing\OpenAiCostsTransport;
use ControLlm\Contracts\Billing\SpendScopeResolver;
use ControLlm\Contracts\Billing\UsageSource;
use ControLlm\Contracts\Events\LlmAlertNotifier;
use ControLlm\Contracts\Events\LlmIncidentGateway;
use ControLlm\Contracts\Execution\RetryEligibilityPolicy;
use ControLlm\Contracts\Prompts\PromptContextProvider;
use ControLlm\Contracts\Prompts\PromptScopeRegistry;
use ControLlm\Contracts\Prompts\ReusableCorrectionProvider;
use ControLlm\Contracts\Providers\BillingSyncAdapter;
use ControLlm\Contracts\Providers\ProviderDriver;
use ControLlm\Contracts\Routing\PurposeAliasResolver;
use ControLlm\Contracts\Routing\TargetEligibilityRule;
use ControLlm\Contracts\Routing\TargetScoringRule;
use ControLlm\Contracts\Security\CredentialResolver;
use ControLlm\Contracts\Security\SecretRedactor;
use ControLlm\Contracts\Settings\RoutingSettingsProvider;
use ControLlm\Contracts\Transport\ProviderSendGate;
use ControLlm\Database\ControLlmSchemaSets;
use ControLlm\Database\PackageSchema;
use ControLlm\Diagnostics\ControLlmDoctorCheck;
use ControLlm\Errors\ControLlmProblemDefinitions;
use ControLlm\Infrastructure\AgentHub\NullAsyncOperationWake;
use ControLlm\Infrastructure\Billing\NullSpendScopeResolver;
use ControLlm\Infrastructure\Config\ConfigCredentialResolver;
use ControLlm\Infrastructure\Config\ConfigRoutingSettingsProvider;
use ControLlm\Infrastructure\Events\NullLlmIncidentGateway;
use ControLlm\Infrastructure\Events\PsrLogLlmAlertNotifier;
use ControLlm\Infrastructure\Prompts\ConfigPromptScopeRegistry;
use ControLlm\Infrastructure\Prompts\NullReusableCorrectionProvider;
use ControLlm\Infrastructure\Security\DefaultSecretRedactor;
use ControLlm\Infrastructure\Security\DenyAuthorizer;
use ControLlm\Infrastructure\Security\SingleTenantContextResolver;
use ControLlm\Infrastructure\Transport\DirectAgentHubCatalogTransport;
use ControLlm\Infrastructure\Transport\DirectAgentHubWebhookTransport;
use ControLlm\Infrastructure\Transport\DirectOpenAiCostsTransport;
use ControLlm\Infrastructure\Transport\DirectSendGate;
use ControLlm\Panels\ControLlmPanelProvider;
use Override;
use Packman\Attributes\Api;
use Packman\Config\Data\TablePrefix;
use Packman\Extensions\Concerns\Composition\ContributesToSlots;
use Packman\Extensions\Concerns\Composition\ProvidesCapabilities;
use Packman\Extensions\Concerns\Composition\ProvidesPanels;
use Packman\Extensions\Concerns\Configuration\Configurable;
use Packman\Extensions\Concerns\Persistence\OwnsSchema;
use Packman\Extensions\Concerns\Runtime\ProvidesDiagnostics;
use Packman\Extensions\Contracts\Composition\WithCapabilities;
use Packman\Extensions\Contracts\Composition\WithPanels;
use Packman\Extensions\Contracts\Composition\WithSlots;
use Packman\Extensions\Contracts\Configuration\WithConfiguration;
use Packman\Extensions\Contracts\Persistence\WithSchema;
use Packman\Extensions\Contracts\Runtime\WithDiagnostics;
use Packman\Plugins\Contracts\Registry\ExtensionPlugin;
use Packman\Plugins\Data\Plugin\PluginManifest;
use Packman\Plugins\Enums\Contributions\Cardinality;
use Packman\Plugins\Enums\Contributions\SlotKind;
use Packman\Plugins\Laravel\PluginRegistrar;

/**
 * Stateless Packman extension plugin composing ControLlm's configuration, schema, capabilities, slots, panels, and diagnostics.
 */
#[Api(since: '1.0')]
final class ControLlmCorePlugin implements ExtensionPlugin, WithCapabilities, WithConfiguration, WithDiagnostics, WithPanels, WithSchema, WithSlots
{
    use Configurable;
    use ContributesToSlots;
    use OwnsSchema;
    use ProvidesCapabilities;
    use ProvidesDiagnostics;
    use ProvidesPanels;

    public function __construct(private readonly TablePrefix $prefix = new TablePrefix('llm_')) {}

    #[Override]
    public function manifest(): PluginManifest
    {
        return new PluginManifest(
            id: 'axiomasoft.controllm',
            version: '1.0.0',
            resourceRoot: dirname(__DIR__, 2),
            databases: ['pgsql'],
        );
    }

    #[Override]
    public function register(PluginRegistrar $registrar): void {}

    #[Override]
    public function configRoot(): string
    {
        return 'controllm';
    }

    #[Override]
    public function defaultConfigPath(): string
    {
        return dirname(__DIR__, 2).'/config/controllm.php';
    }

    /** @return class-string<ControLlmOptions> */
    #[Override]
    public function optionsClass(): string
    {
        return ControLlmOptions::class;
    }

    #[Override]
    public function tablePrefix(): string
    {
        return $this->prefix->value();
    }

    /** @return list<string> */
    #[Override]
    public function tableNouns(): array
    {
        return PackageSchema::TABLE_NOUNS;
    }

    #[Override]
    public function migrationPath(): string
    {
        return dirname(__DIR__, 2).'/database/migrations';
    }

    /** @return list<class-string> */
    #[Override]
    public function schemaSetProviders(): array
    {
        return [ControLlmSchemaSets::class];
    }

    /** @return array<class-string, string> */
    #[Override]
    public function definedCapabilities(): array
    {
        return [
            Authorizer::class => Cardinality::OptionalSingle->value,
            TenantContextResolver::class => Cardinality::OptionalSingle->value,
            ProviderSendGate::class => Cardinality::RequiredSingle->value,
            RoutingSettingsProvider::class => Cardinality::RequiredSingle->value,
            CredentialResolver::class => Cardinality::RequiredSingle->value,
            SecretRedactor::class => Cardinality::RequiredSingle->value,
            RetryEligibilityPolicy::class => Cardinality::RequiredSingle->value,
            LlmAlertNotifier::class => Cardinality::RequiredSingle->value,
            LlmIncidentGateway::class => Cardinality::RequiredSingle->value,
            AsyncOperationWake::class => Cardinality::RequiredSingle->value,
            ReusableCorrectionProvider::class => Cardinality::RequiredSingle->value,
            SpendScopeResolver::class => Cardinality::RequiredSingle->value,
            PromptScopeRegistry::class => Cardinality::RequiredSingle->value,
            UsageSource::class => Cardinality::RequiredSingle->value,
            OpenAiCostsTransport::class => Cardinality::RequiredSingle->value,
            AgentHubCatalogTransport::class => Cardinality::RequiredSingle->value,
            AgentHubWebhookTransport::class => Cardinality::RequiredSingle->value,
        ];
    }

    /** @return array<class-string, class-string> */
    #[Override]
    public function providedCapabilities(): array
    {
        return [
            Authorizer::class => DenyAuthorizer::class,
            TenantContextResolver::class => SingleTenantContextResolver::class,
            ProviderSendGate::class => DirectSendGate::class,
            RoutingSettingsProvider::class => ConfigRoutingSettingsProvider::class,
            CredentialResolver::class => ConfigCredentialResolver::class,
            SecretRedactor::class => DefaultSecretRedactor::class,
            RetryEligibilityPolicy::class => DefaultRetryEligibilityPolicy::class,
            LlmAlertNotifier::class => PsrLogLlmAlertNotifier::class,
            LlmIncidentGateway::class => NullLlmIncidentGateway::class,
            AsyncOperationWake::class => NullAsyncOperationWake::class,
            ReusableCorrectionProvider::class => NullReusableCorrectionProvider::class,
            SpendScopeResolver::class => NullSpendScopeResolver::class,
            PromptScopeRegistry::class => ConfigPromptScopeRegistry::class,
            UsageSource::class => TrackingUsageSource::class,
            OpenAiCostsTransport::class => DirectOpenAiCostsTransport::class,
            AgentHubCatalogTransport::class => DirectAgentHubCatalogTransport::class,
            AgentHubWebhookTransport::class => DirectAgentHubWebhookTransport::class,
        ];
    }

    /** @return array<class-string, array{kind: string, cardinality: string}> */
    #[Override]
    public function definedSlots(): array
    {
        return [
            TargetEligibilityRule::class => [
                'kind' => SlotKind::Restriction->value,
                'cardinality' => Cardinality::Many->value,
            ],
            TargetScoringRule::class => [
                'kind' => SlotKind::Contributor->value,
                'cardinality' => Cardinality::Many->value,
            ],
            PurposeAliasResolver::class => [
                'kind' => SlotKind::Handler->value,
                'cardinality' => Cardinality::Many->value,
            ],
            RetryEligibilityPolicy::class => [
                'kind' => SlotKind::Restriction->value,
                'cardinality' => Cardinality::Many->value,
            ],
            PromptContextProvider::class => [
                'kind' => SlotKind::Contributor->value,
                'cardinality' => Cardinality::Many->value,
            ],
            ProviderDriver::class => [
                'kind' => SlotKind::Handler->value,
                'cardinality' => Cardinality::Many->value,
            ],
            BillingSyncAdapter::class => [
                'kind' => SlotKind::Handler->value,
                'cardinality' => Cardinality::Many->value,
            ],
        ];
    }

    /** @return list<class-string> */
    #[Override]
    public function panelProviders(): array
    {
        return [ControLlmPanelProvider::class];
    }

    /** @return list<class-string> */
    #[Override]
    public function healthChecks(): array
    {
        return [ControLlmDoctorCheck::class];
    }

    /** @return list<class-string> */
    #[Override]
    public function problemProviders(): array
    {
        return [ControLlmProblemDefinitions::class];
    }
}
