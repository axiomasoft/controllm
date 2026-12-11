<?php

declare(strict_types=1);

namespace ControLlm\Errors;

use Packman\Attributes\Api;
use RuntimeException;

/**
 * Thrown when a caller lacks a registered financial and network owner.
 */
#[Api(since: '1.0')]
final class UnsupportedConsumer extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('This caller has no registered financial and network owner. Use the durable analysis workflow.');
    }
}
