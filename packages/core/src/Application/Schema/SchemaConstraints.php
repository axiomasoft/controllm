<?php

declare(strict_types=1);

namespace ControLlm\Application\Schema;

use Attribute;
use Packman\Attributes\Api;

/**
 * Trusted PHP contract metadata for canonical JSON Schema generation; never accepted from model output.
 */
#[Api(since: '1.0')]
#[Attribute(Attribute::TARGET_PARAMETER | Attribute::TARGET_PROPERTY)]
final readonly class SchemaConstraints
{
    /** @param array<string, int|string|bool|list<int|string>> $keywords */
    public function __construct(public array $keywords) {}
}
