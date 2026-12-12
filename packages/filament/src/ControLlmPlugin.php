<?php

declare(strict_types=1);

namespace ControLlm\Filament;

use Closure;
use ControLlm\Filament\Contracts\PromptScopePresentation;
use ControLlm\Filament\Contracts\ResourceActionExtension;
use ControLlm\Filament\Contracts\SubjectLinkResolver;
use ControLlm\Filament\Pages\PromptCompositionPage;
use ControLlm\Filament\Resources\ExecutionTargets\ExecutionTargetResource;
use ControLlm\Filament\Resources\LlmAccounts\LlmAccountResource;
use ControLlm\Filament\Resources\LlmModels\LlmModelResource;
use ControLlm\Filament\Resources\LlmRoutingPolicies\LlmRoutingPolicyResource;
use ControLlm\Filament\Resources\Prompts\PromptResource;
use ControLlm\Filament\Resources\Providers\ProviderResource;
use ControLlm\Filament\Widgets\LlmSpendChartWidget;
use Filament\Contracts\Plugin;
use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use Override;
use Packman\Attributes\Api;
use UnitEnum;

/**
 * Filament 5 plugin for ControLlm administration (fail-closed DENY by default).
 */
#[Api(since: '1.0')]
final class ControLlmPlugin implements Plugin
{
    public const string ID = 'controllm';

    /** @var (Closure(Authenticatable, string, ?Model): bool)|null */
    private ?Closure $authorizer = null;

    private string|UnitEnum|null $navigationGroup = null;

    private string|UnitEnum|null $promptNavigationGroup = null;

    private string|UnitEnum|null $routingNavigationGroup = null;

    private ?SubjectLinkResolver $subjectLinkResolver = null;

    private ?PromptScopePresentation $promptScopePresentation = null;

    private ?ResourceActionExtension $actionExtension = null;

    public static function make(): static
    {
        return app(self::class);
    }

    public static function current(Panel $panel): static
    {
        if (! $panel->hasPlugin(self::ID)) {
            throw new LogicException('Filament panel "'.$panel->getId().'" does not have '.self::class.' registered.');
        }

        $plugin = $panel->getPlugin(self::ID);
        if (! $plugin instanceof self) {
            throw new LogicException('Expected instance of '.self::class.'.');
        }

        return $plugin;
    }

    public static function get(?string $filamentPanel = null): static
    {
        $panel = $filamentPanel === null ? Filament::getCurrentOrDefaultPanel() : Filament::getPanel($filamentPanel);
        if (! $panel instanceof Panel) {
            throw new LogicException('Filament panel "'.($filamentPanel ?? 'default').'" could not be resolved.');
        }

        return self::current($panel);
    }

    #[Override]
    public function getId(): string
    {
        return self::ID;
    }

    /**
     * @param  Closure(Authenticatable, string, ?Model): bool  $callback
     */
    public function authorizeUsing(Closure $callback): static
    {
        $this->authorizer = $callback;

        return $this;
    }

    public function authorize(?Authenticatable $user, string $ability, ?Model $record = null): bool
    {
        if ($this->authorizer === null || $user === null) {
            return false;
        }

        return ($this->authorizer)($user, $ability, $record);
    }

    public function navigationGroup(string|UnitEnum|null $group): static
    {
        $this->navigationGroup = $group;

        return $this;
    }

    public function getNavigationGroup(): string|UnitEnum|null
    {
        if ($this->navigationGroup !== null) {
            return $this->navigationGroup;
        }

        $label = __('controllm::controllm.navigation.group');

        return is_string($label) ? $label : null;
    }

    public function routingNavigationGroup(string|UnitEnum|null $group): static
    {
        $this->routingNavigationGroup = $group;

        return $this;
    }

    public function getRoutingNavigationGroup(): string|UnitEnum|null
    {
        return $this->routingNavigationGroup ?? $this->getNavigationGroup();
    }

    public function promptNavigationGroup(string|UnitEnum|null $group): static
    {
        $this->promptNavigationGroup = $group;

        return $this;
    }

    public function getPromptNavigationGroup(): string|UnitEnum|null
    {
        return $this->promptNavigationGroup ?? $this->getNavigationGroup();
    }

    public function subjectLinkResolver(SubjectLinkResolver $resolver): static
    {
        $this->subjectLinkResolver = $resolver;

        return $this;
    }

    public function getSubjectLinkResolver(): SubjectLinkResolver
    {
        return $this->subjectLinkResolver ?? app(SubjectLinkResolver::class);
    }

    public function promptScopePresentation(PromptScopePresentation $presentation): static
    {
        $this->promptScopePresentation = $presentation;

        return $this;
    }

    public function getPromptScopePresentation(): PromptScopePresentation
    {
        return $this->promptScopePresentation ?? app(PromptScopePresentation::class);
    }

    public function actionExtension(ResourceActionExtension $extension): static
    {
        $this->actionExtension = $extension;

        return $this;
    }

    public function getActionExtension(): ?ResourceActionExtension
    {
        return $this->actionExtension;
    }

    #[Override]
    public function register(Panel $panel): void
    {
        $panel
            ->resources([
                ProviderResource::class,
                LlmModelResource::class,
                LlmAccountResource::class,
                LlmRoutingPolicyResource::class,
                ExecutionTargetResource::class,
                PromptResource::class,
            ])
            ->pages([
                PromptCompositionPage::class,
            ])
            ->widgets([
                LlmSpendChartWidget::class,
            ]);
    }

    #[Override]
    public function boot(Panel $panel): void {}
}
