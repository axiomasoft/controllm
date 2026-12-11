<?php

declare(strict_types=1);

namespace ControLlm\Domain\Enums;

use Packman\Attributes\Api;

/**
 * Provider generation finish reason. `MaxTokens` is gated before `json_decode`.
 */
#[Api(since: '1.0')]
enum FinishReason: string
{
    case Stop = 'stop';
    case MaxTokens = 'max_tokens';
    case Safety = 'safety';
    case Other = 'other';
}
