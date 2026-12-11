<?php

declare(strict_types=1);

namespace ControLlm\Domain\Dto\Schema;

use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class ProviderSchema
{
    /**
     * @param  array<string, mixed>  $definition
     * @param  list<string>  $localOnlyConstraints
     */
    public function __construct(public array $definition, public array $localOnlyConstraints, public string $canonicalHash) {}
}
