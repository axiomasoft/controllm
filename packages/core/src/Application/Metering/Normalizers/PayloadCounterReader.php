<?php

declare(strict_types=1);

namespace ControLlm\Application\Metering\Normalizers;

use ControLlm\Application\Metering\MeteringMath;
use InvalidArgumentException;
use Packman\Attributes\Internal;

/**
 * Exact counter reader for raw provider usage payloads.
 *
 * @internal
 */
#[Internal]
final readonly class PayloadCounterReader
{
    /** @param array<string, mixed> $payload */
    public static function counter(array $payload, string $key): int
    {
        if (! array_key_exists($key, $payload) || $payload[$key] === null) {
            return 0;
        }

        $value = $payload[$key];
        if (is_string($value)) {
            $value = MeteringMath::toInt64Checked($value);
        }
        if (! is_int($value)) {
            throw new InvalidArgumentException("Expected exact integer counter '{$key}'.");
        }

        return MeteringMath::nonNegativeCounter($value, $key);
    }

    /** @param array<string, mixed> $payload */
    public static function requireAny(array $payload, string ...$keys): void
    {
        foreach ($keys as $key) {
            if (isset($payload[$key])) {
                return;
            }
        }

        throw new InvalidArgumentException('Missing provider counters: '.implode(', ', $keys));
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public static function nestedMap(array $payload, string $key): array
    {
        $value = $payload[$key] ?? null;
        if (! is_array($value)) {
            return [];
        }

        /** @var array<string, mixed> $map */
        $map = [];
        foreach ($value as $k => $v) {
            if (is_string($k)) {
                $map[$k] = $v;
            }
        }

        return $map;
    }
}
