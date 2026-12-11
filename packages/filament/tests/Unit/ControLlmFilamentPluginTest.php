<?php

declare(strict_types=1);

namespace ControLlm\Filament\Tests\Unit;

use ControLlm\Filament\Contracts\PromptScopePresentation;
use ControLlm\Filament\Contracts\SubjectLinkResolver;
use ControLlm\Filament\ControLlmPlugin;
use ControLlm\Filament\Internal\ControLlmSurfaceGate;
use ControLlm\Filament\Laravel\ControLlmFilamentServiceProvider;
use ControLlm\Filament\Pages\PromptCompositionPage;
use ControLlm\Filament\Resources\ExecutionTargets\ExecutionTargetResource;
use ControLlm\Filament\Resources\LlmAccounts\LlmAccountResource;
use ControLlm\Filament\Resources\LlmModels\LlmModelResource;
use ControLlm\Filament\Resources\LlmRoutingPolicies\LlmRoutingPolicyResource;
use ControLlm\Filament\Resources\Prompts\PromptResource;
use ControLlm\Filament\Resources\Providers\ProviderResource;
use ControLlm\Filament\Support\DefaultPromptScopePresentation;
use ControLlm\Filament\Support\NullSubjectLinkResolver;
use ControLlm\Filament\Widgets\LlmSpendChartWidget;
use ControLlm\Laravel\ControLlmServiceProvider;
use Filament\Facades\Filament;
use Filament\FilamentServiceProvider;
use Filament\Panel;
use Filament\Support\SupportServiceProvider;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Livewire\LivewireServiceProvider;
use Packman\PackmanServiceProvider;
use Packman\Panels\Data\Subjects\SubjectNode;
use Packman\Panels\Laravel\PanelsServiceProvider;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use Packman\Schema\Laravel\SchemaServiceProvider;
use Packman\Testkit\PackageTestCase;

abstract class ControLlmFilamentTestCase extends PackageTestCase
{
    /** @return list<class-string> */
    protected function getPackageProviders($app): array
    {
        return [
            PackmanServiceProvider::class,
            SchemaServiceProvider::class,
            PluginsServiceProvider::class,
            PanelsServiceProvider::class,
            LivewireServiceProvider::class,
            SupportServiceProvider::class,
            FilamentServiceProvider::class,
            ControLlmServiceProvider::class,
            ControLlmFilamentServiceProvider::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('database.default', 'pgsql');
        $app['config']->set('controllm.connection', 'pgsql');
    }
}

uses(ControLlmFilamentTestCase::class);

it('denies all abilities by default and delegates when authorizeUsing is configured', function (): void {
    $plugin = new ControLlmPlugin;
    $user = new GenericUser(['id' => 1, 'email' => 'admin@example.test']);

    expect($plugin->authorize($user, 'provider.viewAny'))->toBeFalse()
        ->and($plugin->authorize(null, 'provider.viewAny'))->toBeFalse();

    $plugin->authorizeUsing(static fn (Authenticatable $actor, string $ability, ?Model $record): bool => $ability === 'provider.viewAny');

    expect($plugin->authorize($user, 'provider.viewAny'))->toBeTrue()
        ->and($plugin->authorize($user, 'provider.create'))->toBeFalse();

    $panel = Panel::make()
        ->id('admin')
        ->path('admin')
        ->plugin($plugin);

    Filament::registerPanel($panel);
    Filament::setCurrentPanel($panel);

    expect(ControLlmSurfaceGate::allows('provider.viewAny'))->toBeFalse();

    $this->actingAs($user);
    expect(ControLlmSurfaceGate::allows('provider.viewAny'))->toBeTrue()
        ->and(ControLlmSurfaceGate::allows('provider.create'))->toBeFalse();
});

it('registers all 6 resources, PromptCompositionPage, and LlmSpendChartWidget on a Filament panel', function (): void {
    $plugin = new ControLlmPlugin;
    $panel = Panel::make()
        ->id('controllm-test')
        ->path('controllm-test')
        ->plugin($plugin);

    expect($panel->getResources())->toEqualCanonicalizing([
        ProviderResource::class,
        LlmModelResource::class,
        LlmAccountResource::class,
        LlmRoutingPolicyResource::class,
        ExecutionTargetResource::class,
        PromptResource::class,
    ])->and($panel->getPages())->toContain(PromptCompositionPage::class)
        ->and($panel->getWidgets())->toContain(LlmSpendChartWidget::class);
});

it('resolves SubjectLinkResolver and PromptScopePresentation defaults and overrides', function (): void {
    expect(app(SubjectLinkResolver::class))->toBeInstanceOf(NullSubjectLinkResolver::class)
        ->and(app(PromptScopePresentation::class))->toBeInstanceOf(DefaultPromptScopePresentation::class);

    $node = new SubjectNode('default', 'prompt_step', 'global');
    $plugin = new ControLlmPlugin;
    expect($plugin->getSubjectLinkResolver()->urlFor($node))->toBeNull();

    $customResolver = new class implements SubjectLinkResolver
    {
        public function urlFor(SubjectNode $node): ?string
        {
            return 'https://example.test/subjects/'.$node->id;
        }
    };

    $plugin->subjectLinkResolver($customResolver);
    expect($plugin->getSubjectLinkResolver()->urlFor($node))->toBe('https://example.test/subjects/global');
});

it('loads en and ru translations and prompt composition blade view', function (): void {
    expect(__('controllm::controllm.navigation.group', [], 'en'))->toBe('LLM Control')
        ->and(__('controllm::controllm.navigation.group', [], 'ru'))->toBe('Управление LLM')
        ->and(view()->exists('controllm::pages.prompt-composition-page'))->toBeTrue();
});
