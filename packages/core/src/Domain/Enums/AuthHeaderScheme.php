<?php

declare(strict_types=1);

namespace ControLlm\Domain\Enums;

use Packman\Attributes\Api;

#[Api(since: '1.0')]
enum AuthHeaderScheme: string
{
    case XGoogApiKey = 'x-goog-api-key';
    case Bearer = 'bearer';
    case XApiKey = 'x-api-key';
}
