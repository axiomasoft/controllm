<?php

declare(strict_types=1);

namespace ControLlm\Domain\Dto\Requests;

use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Domain\Enums\OperationPurpose;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class RequestIdentity
{
    public string $logicalKey;

    public function __construct(
        public string $recipeHash,
        public string $inputHash,
        public OperationPurpose $purpose,
        public int $semanticReaskOrdinal,
        public string $replayIntentId,
        public ?string $taskPurpose = null,
        public ?string $targetIdentity = null,
    ) {
        foreach ([$recipeHash, $inputHash] as $hash) {
            if (preg_match('/^[a-f0-9]{64}$/D', $hash) !== 1) {
                throw new InvalidArgumentException('Invalid request hash.');
            }
        }
        if ($semanticReaskOrdinal < 0 || $semanticReaskOrdinal > 2 || ! Str::isUuid($replayIntentId)) {
            throw new InvalidArgumentException('Invalid semantic/replay identity.');
        }

        $payload = [
            'version' => 1,
            'recipe_hash' => $recipeHash,
            'input_hash' => $inputHash,
            'purpose' => $purpose->value,
            'semantic_reask_ordinal' => $semanticReaskOrdinal,
            'replay_intent_id' => $replayIntentId,
        ];
        if ($taskPurpose !== null && $taskPurpose !== '') {
            $payload['task_purpose'] = $taskPurpose;
        }
        if ($targetIdentity !== null && $targetIdentity !== '') {
            $payload['target_identity'] = $targetIdentity;
        }

        $this->logicalKey = CanonicalJson::hash($payload);
    }
}
