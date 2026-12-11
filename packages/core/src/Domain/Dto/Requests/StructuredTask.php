<?php

declare(strict_types=1);

namespace ControLlm\Domain\Dto\Requests;

use ControLlm\Application\Validation\SemanticValidator;
use ControLlm\Contracts\Prompts\LlmPurpose;
use ControLlm\Domain\Dto\Schema\CanonicalSchema;
use Packman\Attributes\Api;

/** @template T of object */
#[Api(since: '1.0')]
final readonly class StructuredTask
{
    /**
     * @param  class-string<T>  $responseType
     * @param  SemanticValidator<T>  $validator
     */
    public function __construct(
        public string $responseType,
        public PromptSnapshot $prompt,
        public LlmPurpose|string $purpose,
        public SemanticValidator $validator,
        public CanonicalSchema $schema,
    ) {}
}
