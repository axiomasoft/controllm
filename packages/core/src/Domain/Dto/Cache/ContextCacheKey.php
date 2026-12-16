<?php

declare(strict_types=1);

namespace ControLlm\Domain\Dto\Cache;

use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use InvalidArgumentException;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class ContextCacheKey
{
    public string $hash;

    public function __construct(public PinnedLlmContext $context, public string $systemHash, public string $schemaToolPolicyHash,
        public string $representationHash, public string $contentOrderingHash)
    {
        foreach ([$systemHash, $schemaToolPolicyHash, $representationHash, $contentOrderingHash] as $hash) {
            if (preg_match('/^[a-f0-9]{64}$/D', $hash) !== 1) {
                throw new InvalidArgumentException('Invalid immutable cache identity.');
            }
        }
        $this->hash = hash('sha256', CanonicalJson::encode([$context->provider, $context->account, $context->apiVersion,
            $context->model, $systemHash, $schemaToolPolicyHash, $representationHash, $contentOrderingHash]));
    }
}
