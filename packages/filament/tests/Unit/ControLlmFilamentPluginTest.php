<?php

declare(strict_types=1);

namespace ControLlm\Filament\Tests\Unit;

use ControLlm\Filament\Contracts\PromptScopePresentation;
use ControLlm\Filament\Contracts\SubjectLinkResolver;
use ControLlm\Filament\ControLlmPlugin;
use ControLlm\Filament\Internal\ControLlmSurfaceGate;
use ControLlm\Filament\Internal\OptionLabels;
use ControLlm\Filament\Laravel\ControLlmFilamentServiceProvider;
use ControLlm\Filament\Pages\PromptCompositionPage;
use ControLlm\Filament\Resources\ExecutionTargets\ExecutionTargetResource;
use ControLlm\Filament\Resources\LlmAccounts\LlmAccountResource;
use ControLlm\Filament\Resources\LlmModels\LlmModelResource;
use ControLlm\Filament\Resources\LlmModels\Pages\EditLlmModel;
use ControLlm\Filament\Resources\LlmModels\Schemas\LlmModelForm;
use ControLlm\Filament\Resources\LlmRoutingPolicies\LlmRoutingPolicyResource;
use ControLlm\Filament\Resources\Prompts\Pages\ViewPrompt;
use ControLlm\Filament\Resources\Prompts\PromptResource;
use ControLlm\Filament\Resources\Providers\Pages\CreateProvider;
use ControLlm\Filament\Resources\Providers\Pages\EditProvider;
use ControLlm\Filament\Resources\Providers\ProviderResource;
use ControLlm\Filament\Support\DefaultPromptScopePresentation;
use ControLlm\Filament\Support\NullSubjectLinkResolver;
use ControLlm\Filament\Widgets\LlmSpendChartWidget;
use ControLlm\Infrastructure\Eloquent\LlmModel;
use ControLlm\Laravel\ControLlmServiceProvider;
use Filament\Facades\Filament;
use Filament\FilamentServiceProvider;
use Filament\Panel;
use Filament\Schemas\Schema;
use Filament\Support\SupportServiceProvider;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Livewire\LivewireServiceProvider;
use Packman\PackmanServiceProvider;
use Packman\Panels\Data\Subjects\SubjectNode;
use Packman\Panels\Laravel\PanelsServiceProvider;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use Packman\Schema\Laravel\SchemaServiceProvider;
use Packman\Testkit\PackageTestCase;
use ReflectionMethod;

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

it('separates prompt and policy groups with the configured group as fallback', function (): void {
    $plugin = (new ControLlmPlugin)->navigationGroup('Common');
    $panel = Panel::make()->id('groups')->path('groups')->plugin($plugin);
    Filament::registerPanel($panel);
    Filament::setCurrentPanel($panel);
    expect(PromptResource::getNavigationGroup())->toBe('Common')
        ->and(LlmRoutingPolicyResource::getNavigationGroup())->toBe('Common');

    $plugin->routingNavigationGroup('Routing')->promptNavigationGroup('Prompts');
    expect(PromptResource::getNavigationGroup())->toBe('Prompts')
        ->and(PromptCompositionPage::getNavigationGroup())->toBe('Prompts')
        ->and(LlmRoutingPolicyResource::getNavigationGroup())->toBe('Routing')
        ->and(LlmModelResource::getNavigationGroup())->toBe('Common');
});

it('localizes the administration navigation labels', function (): void {
    app()->setLocale('ru');
    expect(ProviderResource::getNavigationLabel())->toBe('Провайдеры')
        ->and(LlmModelResource::getNavigationLabel())->toBe('Модели')
        ->and(LlmAccountResource::getNavigationLabel())->toBe('Аккаунты и квоты')
        ->and(LlmRoutingPolicyResource::getNavigationLabel())->toBe('Правила выбора модели')
        ->and(PromptResource::getNavigationLabel())->toBe('Инструкции');
    app()->setLocale('en');
    expect(PromptResource::getNavigationLabel())->toBe('Prompts');
});

it('keeps extension fields and omitted JSON sections while replacing selected TTLs', function (): void {
    $page = new EditLlmModel;
    $page->record = new LlmModel([
        'capabilities' => ['extra' => ['nested' => true], 'prompt_cache_ttls' => ['30m', '12h']],
        'pricing' => ['extra' => 'retain', 'input_per_1m' => 100],
    ]);
    $save = new ReflectionMethod($page, 'mutateFormDataBeforeSave');
    $data = $save->invoke($page, ['capabilities' => ['prompt_cache_ttls' => ['12h']]]);
    expect($data['capabilities']['extra'])->toBe(['nested' => true])
        ->and($data['capabilities']['prompt_cache_ttls'])->toBe(['12h'])
        ->and($data['pricing'])->toBe($page->record->pricing);
    $data = $save->invoke($page, ['pricing' => ['input_per_1m' => '42']]);
    expect($data['pricing'])->toBe(['extra' => 'retain', 'input_per_1m' => 42])
        ->and($data['capabilities']['extra'])->toBe(['nested' => true]);
});

it('resolves both dictionaries without fallback and preserves interpolation parameters', function (): void {
    $root = dirname(__DIR__, 2).'/resources/lang/';
    $en = Arr::dot(require $root.'en/controllm.php');
    $ru = Arr::dot(require $root.'ru/controllm.php');
    expect(array_keys($ru))->toEqualCanonicalizing(array_keys($en));

    foreach ($en as $key => $message) {
        $path = 'controllm::controllm.'.$key;
        expect(__($path, [], 'en'))->toBe($message)->not->toBe($path)
            ->and(__($path, [], 'ru'))->toBe($ru[$key])->not->toBe($path);
        preg_match_all('/:[a-z_]+/', $message, $english);
        preg_match_all('/:[a-z_]+/', $ru[$key], $russian);
        expect($russian[0])->toEqualCanonicalizing($english[0]);
    }
});

it('switches catalogue and prompt text at runtime without translating protocol values', function (): void {
    foreach (['ru', 'en'] as $locale) {
        app()->setLocale($locale);
        $options = OptionLabels::translate(LlmModelForm::EFFORTS);
        expect(ProviderResource::getModelLabel())->toBe($locale === 'ru' ? 'Провайдер' : 'Provider')
            ->and(__('controllm::controllm.ui.prompt_settings'))->toBe($locale === 'ru' ? 'Настройки инструкции' : 'Prompt Settings')
            ->and(array_keys($options))->toBe(array_keys(LlmModelForm::EFFORTS))
            ->and($options['high'])->toBe($locale === 'ru' ? 'Высокий' : 'High')
            ->and(OptionLabels::label('custom_effort'))->toBe('custom_effort');
    }
});

it('renders provider connection fields in the current locale without changing transport codes', function (): void {
    foreach ([
        'ru' => ['Код провайдера', 'Тип подключения', 'Тип транспорта', 'Адрес API'],
        'en' => ['Provider code', 'Driver', 'Transport kind', 'API Base URL'],
    ] as $locale => $labels) {
        app()->setLocale($locale);
        $fields = ProviderResource::form(Schema::make(new CreateProvider))->getFlatFields(withHidden: true);
        expect([
            $fields['code']->getLabel(),
            $fields['driver']->getLabel(),
            $fields['transport_kind']->getLabel(),
            $fields['base_url']->getLabel(),
        ])->toBe($labels)
            ->and($fields['transport_kind']->getDefaultState())->toBe('direct_api');
    }
});

it('renders complete page titles in the current locale without concatenating model labels', function (): void {
    $create = new CreateProvider;
    $edit = new EditProvider;
    $view = new ViewPrompt;

    foreach ([
        'ru' => ['Создание провайдера', 'Редактирование провайдера', 'Просмотр инструкции'],
        'en' => ['Create provider', 'Edit provider', 'View prompt'],
    ] as $locale => $titles) {
        app()->setLocale($locale);
        expect([$create->getTitle(), $edit->getTitle(), $view->getTitle()])->toBe($titles);
    }
});
