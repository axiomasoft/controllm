<?php

declare(strict_types=1);

namespace ControLLM\Laravel;

use ControLLM\Catalog\Ed25519SnapshotSigner;
use ControLLM\Catalog\Ed25519SnapshotVerifier;
use ControLLM\Contracts\Contracts\IssuerSignatureVerifier;
use ControLLM\Contracts\Math\DualValuationCalculator;
use ControLLM\Contracts\Math\OutputClampingCalculator;
use Illuminate\Support\ServiceProvider;

final class ControLLMServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(DualValuationCalculator::class);
        $this->app->singleton(OutputClampingCalculator::class);
        $this->app->singleton(Ed25519SnapshotSigner::class);
        $this->app->singleton(Ed25519SnapshotVerifier::class);
        $this->app->bind(IssuerSignatureVerifier::class, Ed25519SnapshotVerifier::class);
    }

    public function boot(): void
    {
        // Host-managed migrations only.
    }
}
