<?php

declare(strict_types=1);

namespace ControLLM\Tariffler;

use Illuminate\Support\ServiceProvider;

final class ControLLMTarifflerServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(AiCreditsMeterDefinition::class);
        $this->app->singleton(TarifflerScopeResolver::class);
    }

    public function boot(): void
    {
        // Host-managed migrations only.
    }
}
