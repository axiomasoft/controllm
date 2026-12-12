<?php

declare(strict_types=1);

namespace ControLlm\Laravel\Registrars;

use ControLlm\Application\Billing\AccountSpendWindowReader;
use ControLlm\Application\Billing\BudgetGuardPolicy;
use ControLlm\Application\Execution\ReceiptPolicies;
use ControLlm\Application\Providers\ProviderDriverRegistry;
use ControLlm\Application\Routing\Budget\QuotaWindowCheck;
use ControLlm\Application\Routing\Budget\SpendBudgetCheck;
use ControLlm\Application\Routing\FailureDispositionHandler;
use ControLlm\Application\Routing\Policies\CompositeRetryEligibilityPolicy;
use ControLlm\Application\Routing\Policies\DefaultRetryEligibilityPolicy;
use ControLlm\Application\Routing\PricingSnapshotFactory;
use ControLlm\Application\Routing\RoutingRulePipeline;
use ControLlm\Application\Routing\SmartTargetResolver;
use ControLlm\Application\Routing\SpendScopeLockKey;
use ControLlm\Configuration\ControLlmOptions;
use ControLlm\Configuration\LocksOptions;
use ControLlm\Configuration\RoutingOptions;
use ControLlm\Contracts\Events\LlmAlertNotifier;
use ControLlm\Contracts\Events\LlmIncidentGateway;
use ControLlm\Contracts\Execution\RetryEligibilityPolicy;
use ControLlm\Contracts\Routing\PurposeAliasResolver;
use ControLlm\Contracts\Routing\TargetEligibilityRule;
use ControLlm\Contracts\Routing\TargetScoringRule;
use ControLlm\Contracts\Settings\RoutingSettingsProvider;
use ControLlm\Infrastructure\Repositories\Catalog\LlmAccountRepository;
use ControLlm\Infrastructure\Repositories\Catalog\LlmRoutingPolicyRepository;
use Illuminate\Contracts\Foundation\Application;
use Override;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Foundation\Concerns\RegistersNothingOnBoot;
use Packman\Foundation\Contracts\PackageRegistrar;
use Packman\Plugins\Contracts\Contributions\Extensions;
use Packman\Plugins\Data\Contributions\SlotContribution;

/**
 * Registers ControLlm routing rule pipeline, Packman slot bindings, retry policy, and SmartTargetResolver.
 */
#[Spi(kind: SpiKind::Call, since: '1.0')]
final class ControLlmRoutingRegistrar implements PackageRegistrar
{
    use RegistersNothingOnBoot;

    #[Override]
    public function register(Application $app): void
    {
        $app->bind(DefaultRetryEligibilityPolicy::class, static fn (): DefaultRetryEligibilityPolicy => new DefaultRetryEligibilityPolicy);
        $app->bindIf(RetryEligibilityPolicy::class, static function (Application $app): RetryEligibilityPolicy {
            $hostPolicies = $app->bound(Extensions::class)
                ? $app->make(Extensions::class)->resolve(RetryEligibilityPolicy::class)
                : [];

            return $hostPolicies === []
                ? $app->make(DefaultRetryEligibilityPolicy::class)
                : new CompositeRetryEligibilityPolicy(
                    $app->make(DefaultRetryEligibilityPolicy::class),
                    $hostPolicies,
                );
        });

        $app->bind(RoutingRulePipeline::class, static function (Application $app): RoutingRulePipeline {
            $eligibility = self::resolveKeyedSlot($app, TargetEligibilityRule::class);
            $scoring = self::resolveKeyedSlot($app, TargetScoringRule::class);
            $aliases = self::resolveAliasSlot($app);

            return new RoutingRulePipeline(
                routingOptions: $app->make(RoutingOptions::class),
                hostEligibilityRules: $eligibility,
                scoringRules: $scoring,
                aliasResolvers: $aliases,
            );
        });

        $app->bind(LlmRoutingPolicyRepository::class, static fn (Application $app): LlmRoutingPolicyRepository => new LlmRoutingPolicyRepository(
            aliasResolvers: $app->make(RoutingRulePipeline::class)->aliasResolvers(),
            options: $app->make(ControLlmOptions::class),
        ));

        $app->bind(QuotaWindowCheck::class, static fn (): QuotaWindowCheck => new QuotaWindowCheck);
        $app->bind(SpendBudgetCheck::class, static fn (Application $app): SpendBudgetCheck => new SpendBudgetCheck(
            $app->make(AccountSpendWindowReader::class),
        ));
        $app->bind(PricingSnapshotFactory::class, static fn (Application $app): PricingSnapshotFactory => new PricingSnapshotFactory(
            drivers: $app->make(ProviderDriverRegistry::class),
        ));
        $app->bind(FailureDispositionHandler::class, static fn (Application $app): FailureDispositionHandler => new FailureDispositionHandler(
            accounts: $app->make(LlmAccountRepository::class),
            spendReader: $app->make(AccountSpendWindowReader::class),
            settings: $app->make(RoutingSettingsProvider::class),
            receiptPolicies: $app->make(ReceiptPolicies::class),
            alerts: $app->make(LlmAlertNotifier::class),
            incidents: $app->make(LlmIncidentGateway::class),
            options: $app->make(ControLlmOptions::class),
            budgetPolicy: $app->make(BudgetGuardPolicy::class),
        ));
        $app->bind(SpendScopeLockKey::class, static fn (Application $app): SpendScopeLockKey => new SpendScopeLockKey(
            $app->make(LocksOptions::class),
        ));

        $app->bind(SmartTargetResolver::class, static fn (Application $app): SmartTargetResolver => new SmartTargetResolver(
            policies: $app->make(LlmRoutingPolicyRepository::class),
            accounts: $app->make(LlmAccountRepository::class),
            spendReader: $app->make(AccountSpendWindowReader::class),
            settings: $app->make(RoutingSettingsProvider::class),
            receiptPolicies: $app->make(ReceiptPolicies::class),
            alerts: $app->make(LlmAlertNotifier::class),
            incidents: $app->make(LlmIncidentGateway::class),
            options: $app->make(ControLlmOptions::class),
            budgetPolicy: $app->make(BudgetGuardPolicy::class),
            pipeline: $app->make(RoutingRulePipeline::class),
            quotaCheck: $app->make(QuotaWindowCheck::class),
            spendCheck: $app->make(SpendBudgetCheck::class),
            pricingFactory: $app->make(PricingSnapshotFactory::class),
            failureHandler: $app->make(FailureDispositionHandler::class),
            drivers: $app->make(ProviderDriverRegistry::class),
        ));
    }

    /**
     * @template T of TargetEligibilityRule|TargetScoringRule
     *
     * @param  class-string<T>  $slot
     * @return list<T>
     */
    private static function resolveKeyedSlot(Application $app, string $slot): array
    {
        if (! $app->bound(Extensions::class)) {
            return [];
        }

        $extensions = $app->make(Extensions::class);
        $contributions = $extensions->contributions($slot);
        if ($contributions === []) {
            return [];
        }

        /** @var list<array{contribution: SlotContribution, instance: T}> $rows */
        $rows = [];
        foreach ($contributions as $contribution) {
            /** @var T $instance */
            $instance = $app->make($contribution->implementation);
            $rows[] = ['contribution' => $contribution, 'instance' => $instance];
        }

        usort($rows, static function (array $left, array $right): int {
            $prioCmp = $left['contribution']->priority <=> $right['contribution']->priority;
            if ($prioCmp !== 0) {
                return $prioCmp;
            }

            $pluginCmp = strcmp($left['contribution']->pluginId, $right['contribution']->pluginId);
            if ($pluginCmp !== 0) {
                return $pluginCmp;
            }

            return strcmp($left['instance']->key(), $right['instance']->key());
        });

        return array_map(static fn (array $row): object => $row['instance'], $rows);
    }

    /**
     * @return list<PurposeAliasResolver>
     */
    private static function resolveAliasSlot(Application $app): array
    {
        if (! $app->bound(Extensions::class)) {
            return [];
        }

        $extensions = $app->make(Extensions::class);
        $contributions = $extensions->contributions(PurposeAliasResolver::class);
        if ($contributions === []) {
            return [];
        }

        usort($contributions, static function (SlotContribution $left, SlotContribution $right): int {
            $prioCmp = $left->priority <=> $right->priority;
            if ($prioCmp !== 0) {
                return $prioCmp;
            }

            $pluginCmp = strcmp($left->pluginId, $right->pluginId);
            if ($pluginCmp !== 0) {
                return $pluginCmp;
            }

            return strcmp($left->id, $right->id);
        });

        $resolved = [];
        foreach ($contributions as $contribution) {
            $instance = $app->make($contribution->implementation);
            if ($instance instanceof PurposeAliasResolver) {
                $resolved[] = $instance;
            }
        }

        return $resolved;
    }
}
