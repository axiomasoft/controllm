<?php

declare(strict_types=1);

namespace ControLlm\Domain\Dto\Prompt;

use Packman\Attributes\Api;

/**
 * `responseJsonSchema` для structured output — обёртка над массивом от
 * `JsonSchemaGenerator`. Держим доменной DTO, а не сырым `array`/фреймворковым
 * `Illuminate\JsonSchema\JsonSchema` (тот — для миграций/валидации запросов, другая семантика).
 */
#[Api(since: '1.0')]
final readonly class JsonSchema
{
    /**
     * @param  array<string, mixed>  $schema
     */
    public function __construct(
        public array $schema,
    ) {}
}
