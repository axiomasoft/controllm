<?php

declare(strict_types=1);

namespace ControLLM\Contracts\Data;

final readonly class ModelSpec
{
    public function __construct(
        public string $provider,
        public string $model,
        public ?ModelCapabilities $capabilities = null,
    ) {}
}
