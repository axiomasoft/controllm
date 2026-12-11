<?php

declare(strict_types=1);

namespace ControLlm\Domain\Dto\Requests;

use ControLlm\Contracts\Prompts\LlmPurpose;
use ControLlm\Domain\Dto\Schema\CanonicalSchema;
use InvalidArgumentException;
use Packman\Attributes\Api;

/** One immutable semantic step, independent of the billable operation purpose. */
#[Api(since: '1.0')]
final readonly class TaskSnapshot
{
    public function __construct(
        public LlmPurpose|string $purpose,
        public PromptSnapshot $prompt,
        public CanonicalSchema $schema,
        public int $contractVersion = 1,
    ) {
        if ($contractVersion !== 1) {
            throw new InvalidArgumentException('Unsupported task snapshot contract version.');
        }
    }

    /** @return array<string, mixed> */
    public function fields(): array
    {
        $purposeValue = $this->purpose instanceof LlmPurpose ? $this->purpose->value : $this->purpose;

        return [
            'purpose' => $purposeValue,
            'contract_version' => $this->contractVersion,
            'prompt_content' => $this->prompt->content,
            'prompt_version' => $this->prompt->version,
            'prompt_hash' => $this->prompt->hash,
            'schema' => $this->schema->object(),
            'schema_hash' => $this->schema->hash,
        ];
    }
}
