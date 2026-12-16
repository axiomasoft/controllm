<?php

declare(strict_types=1);

namespace ControLlm\Domain\Enums;

use Packman\Attributes\Api;

/**
 * Billable AI modality groups for pre-flight upper-bound proofs and metering.
 */
#[Api(since: '1.3')]
enum Modality: string
{
    case Text = 'text';
    case Reasoning = 'reasoning';
    case AudioIn = 'audio_in';
    case AudioOut = 'audio_out';
    case Image = 'image';
    case Embedding = 'embedding';
    case Ocr = 'ocr';
    case CacheStorage = 'cache_storage';
}
