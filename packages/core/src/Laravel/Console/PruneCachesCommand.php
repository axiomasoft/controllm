<?php

declare(strict_types=1);

namespace ControLlm\Laravel\Console;

use Carbon\CarbonImmutable;
use ControLlm\Infrastructure\Repositories\Cache\AssetReadRepository;
use ControLlm\Infrastructure\Repositories\Cache\AssetRepository;
use ControLlm\Infrastructure\Repositories\Request\CallScopeRepository;
use ControLlm\Infrastructure\Repositories\Request\ProviderRow;
use Illuminate\Console\Command;
use Override;
use Packman\Attributes\Api;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Lists or prunes expired provider file assets, context caches, and ephemeral call-scope state.
 */
#[Api(since: '1.0')]
#[AsCommand(name: 'llm:caches')]
final class PruneCachesCommand extends Command
{
    #[Override]
    protected $signature = 'llm:caches
        {action=prune : list|prune}
        {--hits : Show cache hit metrics instead of active cache entries}
        {--window=24 : Window in hours for --hits (1..8760)}';

    #[Override]
    protected $description = 'Inspect or prune expired provider file assets, context caches, and call-scope state';

    public function handle(
        AssetReadRepository $assets,
        AssetRepository $assetStore,
        CallScopeRepository $callScopes,
    ): int {
        $action = $this->argument('action');
        if ($action === 'prune') {
            $pruned = $assetStore->pruneExpired();
            $scopesAffected = $callScopes->pruneExpired(CarbonImmutable::now('UTC'));
            $this->info(sprintf(
                'Pruned expired assets: files=%d, caches=%d, call_scopes=%d.',
                $pruned['files'],
                $pruned['caches'],
                $scopesAffected,
            ));

            return self::SUCCESS;
        }

        if ($action !== 'list') {
            $this->error('Unsupported action. Expected list or prune.');

            return self::FAILURE;
        }

        if ($this->option('hits') === true) {
            $hours = filter_var($this->option('window'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 8760]]);
            if ($hours === false) {
                $this->error('Invalid --window. Expected 1..8760 hours.');

                return self::FAILURE;
            }

            $this->table(
                ['purpose', 'calls', 'prompt_tokens', 'cached_tokens'],
                array_map(static fn (ProviderRow $r): array => [
                    $r->string('purpose'),
                    $r->int('calls'),
                    $r->nullableInt('prompt_tokens'),
                    $r->nullableInt('cached_tokens'),
                ], $assets->cacheHits($hours)),
            );

            return self::SUCCESS;
        }

        $this->table(
            ['provider', 'account', 'api', 'model', 'cache', 'expires_at'],
            array_map(static fn (ProviderRow $r): array => [
                $r->string('provider'),
                $r->string('account_id'),
                $r->string('api_surface'),
                $r->string('model'),
                $r->string('provider_name'),
                $r->string('expires_at'),
            ], $assets->activeCaches()),
        );

        return self::SUCCESS;
    }
}
