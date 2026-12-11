<?php

declare(strict_types=1);

namespace ControLlm\Infrastructure\Time;

use LogicException;
use Packman\Attributes\Internal;

/**
 * Typed monotonic clock. `hrtime(true)` degrades to float on 32-bit builds, so 64-bit PHP is enforced.
 *
 * @internal
 */
#[Internal]
final class Monotonic
{
    public static function nanoseconds(): int
    {
        $nanoseconds = hrtime(true);

        return is_int($nanoseconds)
            ? $nanoseconds
            : throw new LogicException('hrtime() returned a float; a 64-bit PHP build is required.');
    }

    public static function seconds(): float
    {
        return self::nanoseconds() / 1_000_000_000;
    }
}
