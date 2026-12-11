<?php

declare(strict_types=1);

namespace ControLlm\Domain\Dto\Requests;

use Packman\Attributes\Api;

/** A provider codec result, before canonical model-schema/semantic validation. */
#[Api(since: '1.0')]
final readonly class GenerationResponse
{
    public function __construct(
        public string $modelJson,
        public string $finishReason,
        public bool $unexpectedContent = false,
        public ?string $interactionId = null,
    ) {}
}
