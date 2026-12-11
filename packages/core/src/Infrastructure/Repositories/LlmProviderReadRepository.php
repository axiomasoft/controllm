<?php

declare(strict_types=1);

namespace ControLlm\Infrastructure\Repositories;

use ControLlm\Configuration\ControLlmOptions;
use ControLlm\Infrastructure\Eloquent\Provider;
use Illuminate\Database\Eloquent\Collection;
use Packman\Attributes\Api;

/**
 * Read repository for active LLM providers.
 */
#[Api(since: '1.0')]
final readonly class LlmProviderReadRepository
{
    public function __construct(
        private ControLlmOptions $options = new ControLlmOptions,
    ) {}

    /** @return Collection<int, Provider> */
    public function active(): Collection
    {
        $query = Provider::on($this->options->connection)->where('is_active', true);
        $query->getQuery()->orderBy('code');

        return $query->get();
    }
}
