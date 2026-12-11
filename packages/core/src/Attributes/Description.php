<?php

declare(strict_types=1);

namespace ControLlm\Attributes;

use Attribute;
use Packman\Attributes\Api;

/**
 * Semantic description of a contract field or enum case, propagated into `schema.description`.
 */
#[Api(since: '1.0')]
#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER | Attribute::TARGET_CLASS_CONSTANT)]
final readonly class Description
{
    public function __construct(public string $text) {}
}
