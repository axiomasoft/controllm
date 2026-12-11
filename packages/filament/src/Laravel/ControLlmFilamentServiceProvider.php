<?php

declare(strict_types=1);

namespace ControLlm\Filament\Laravel;

use ControLlm\Contracts\Prompts\PromptScopeRegistry;
use ControLlm\Filament\Contracts\PromptScopePresentation;
use ControLlm\Filament\Contracts\SubjectLinkResolver;
use ControLlm\Filament\ControLlmPlugin;
use ControLlm\Filament\Support\DefaultPromptScopePresentation;
use ControLlm\Filament\Support\NullSubjectLinkResolver;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Override;
use Packman\Attributes\Internal;

/**
 * Laravel service provider for `axiomasoft/controllm-filament`.
 *
 * @internal
 */
#[Internal]
final class ControLlmFilamentServiceProvider extends ServiceProvider
{
    #[Override]
    public function register(): void
    {
        $this->app->bindIf(SubjectLinkResolver::class, NullSubjectLinkResolver::class);
        $this->app->bindIf(
            PromptScopePresentation::class,
            static fn (Application $app): PromptScopePresentation => new DefaultPromptScopePresentation(
                $app->make(PromptScopeRegistry::class),
            ),
        );
        $this->app->bindIf(ControLlmPlugin::class, static fn (): ControLlmPlugin => new ControLlmPlugin);
    }

    public function boot(): void
    {
        $this->loadTranslationsFrom(__DIR__.'/../../resources/lang', 'controllm');
        $this->loadViewsFrom(__DIR__.'/../../resources/views', 'controllm');
    }
}
