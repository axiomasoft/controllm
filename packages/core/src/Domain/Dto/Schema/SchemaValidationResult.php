<?php

declare(strict_types=1);

namespace ControLlm\Domain\Dto\Schema;

use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class SchemaValidationResult
{
    /** @param list<string> $errors */
    public function __construct(public array $errors, public bool $splitRequired = false) {}

    public function valid(): bool
    {
        return $this->errors === [];
    }
}
