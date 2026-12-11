<?php

declare(strict_types=1);

namespace ControLlm\Domain\Enums;

use Packman\Attributes\Api;

#[Api(since: '1.0')]
enum OperationPurpose: string
{
    case Generate = 'generate';
    case CacheCreate = 'cache_create';
    case CacheRefresh = 'cache_refresh';
    case CacheStorage = 'cache_storage';
    case FileUpload = 'file_upload';
    case Lookup = 'lookup';
    case Delete = 'delete';
    case InputTokenCount = 'input_token_count';
}
