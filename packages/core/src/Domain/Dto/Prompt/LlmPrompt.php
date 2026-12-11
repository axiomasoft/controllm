<?php

declare(strict_types=1);

namespace ControLlm\Domain\Dto\Prompt;

use Packman\Attributes\Api;

/**
 * Промт одного вызова. `systemPart` — байт-в-байт стабильная между вызовами системная
 * часть (композиция правил + блок схем): база implicit-кэша всех провайдеров
 * — инвариант держит вызывающий код (`PromptComposer`), не этот DTO.
 *
 * @param  list<string>  $userParts
 * @param  list<LlmFileHandle>  $fileRefs
 */
#[Api(since: '1.0')]
final readonly class LlmPrompt
{
    /**
     * @param  list<string>  $userParts
     * @param  list<LlmFileHandle>  $fileRefs
     */
    public function __construct(
        public string $systemPart,
        public array $userParts = [],
        public array $fileRefs = [],
    ) {}
}
