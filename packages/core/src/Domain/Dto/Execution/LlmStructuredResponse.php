<?php

declare(strict_types=1);

namespace ControLlm\Domain\Dto\Execution;

use ControLlm\Domain\Enums\FinishReason;
use Packman\Attributes\Api;

/**
 * Ответ structured generation — `$data` decoded JSON ПО СХЕМЕ, ещё не
 * гидратирован в конкретный Data-класс: гидрация и доменная валидация — ответственность
 * `StructuredTaskValidator`, а не этого транспортного слоя. `finishReason` обязателен
 * (не nullable) — гейт MAX_TOKENS применяется ДО json_decode.
 *
 * @param  array<string, mixed>  $data
 */
#[Api(since: '1.0')]
final readonly class LlmStructuredResponse
{
    /** @param array<string, mixed> $data */
    public function __construct(
        public array $data,
        public LlmUsage $usage,
        public FinishReason $finishReason,
        public string $raw,
    ) {}
}
