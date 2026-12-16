<?php

declare(strict_types=1);

namespace ControLlm\Application\Providers;

use InvalidArgumentException;
use Packman\Attributes\Internal;

/**
 * Validates the pinned Gemini sampling options shared by the generateContent and Interactions codecs.
 */
#[Internal]
final readonly class GeminiSamplingOptions
{
    /**
     * @param  array<string, bool|int|string|null>  $options
     *
     * @throws InvalidArgumentException when temperature, top_p or top_k is outside the Gemini range
     */
    public static function assertValid(array $options): void
    {
        $temperature = $options['temperature'] ?? null;
        $topP = $options['top_p'] ?? null;
        $topK = $options['top_k'] ?? null;

        if ($temperature !== null && ! self::isDecimalWithin($temperature, '0', '2')) {
            throw new InvalidArgumentException('Invalid pinned generation bounds.');
        }
        if ($topP !== null && ! self::isDecimalWithin($topP, '0', '1')) {
            throw new InvalidArgumentException('Invalid pinned generation bounds.');
        }
        if ($topK !== null && (! is_int($topK) || $topK < 1)) {
            throw new InvalidArgumentException('Invalid pinned generation bounds.');
        }
    }

    /**
     * @param  numeric-string  $min
     * @param  numeric-string  $max
     */
    private static function isDecimalWithin(bool|int|string $value, string $min, string $max): bool
    {
        if (! is_string($value) && ! is_int($value)) {
            return false;
        }

        $decimal = (string) $value;
        if (preg_match('/^\d+(?:\.\d+)?$/D', $decimal) !== 1 || ! is_numeric($decimal)) {
            return false;
        }

        $dotPos = strpos($decimal, '.');
        $scale = $dotPos === false ? 0 : strlen($decimal) - $dotPos - 1;
        if ($scale > 18) {
            return false;
        }

        return bccomp($decimal, $min, $scale) >= 0 && bccomp($decimal, $max, $scale) <= 0;
    }
}
