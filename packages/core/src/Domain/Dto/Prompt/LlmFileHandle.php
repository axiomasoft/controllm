<?php

declare(strict_types=1);

namespace ControLlm\Domain\Dto\Prompt;

use Packman\Attributes\Api;
use Carbon\CarbonImmutable;

/**
 * Ссылка на файл, загруженный провайдеру через Files API (Gemini: 48ч TTL).
 * `uri` — provider-специфичный идентификатор (`files/xxx`), домен его не парсит.
 */
#[Api(since: '1.0')]
final readonly class LlmFileHandle
{
    public function __construct(
        public string $uri,
        public CarbonImmutable $expiresAt,
    ) {}
}
