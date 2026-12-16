<?php

declare(strict_types=1);

namespace ControLlm\Application\Metering;

use InvalidArgumentException;
use OverflowException;
use Packman\Attributes\Api;

/**
 * Exact BCMath and integer-bounds enforcement for metering counters, costs, and AI credits (zero float math).
 */
#[Api(since: '1.3')]
final readonly class MeteringMath
{
    public const int MAX_COUNTER = 1_000_000_000_000;

    public const int MAX_PROVIDER_COST_MICROS = 1_000_000_000_000_000;

    public const string MAX_PROVIDER_COST_AMOUNT = '1000000000.00000000';

    public const string MAX_CREDITS_MINOR = '10000000000000000000000000000';

    public const int MAX_JSON_SAFE_INT = 9_007_199_254_740_991;

    public static function nonNegativeCounter(int $value, string $field = 'counter'): int
    {
        if ($value < 0 || $value > self::MAX_COUNTER) {
            throw new InvalidArgumentException("Counter {$field} must be within [0, ".self::MAX_COUNTER."], got {$value}.");
        }

        return $value;
    }

    /** @return numeric-string */
    public static function nonNegativeIntString(string $value, string $field = 'amount'): string
    {
        if ($value === '' || preg_match('/^(?:0|[1-9][0-9]*)$/D', $value) !== 1 || ! is_numeric($value)) {
            throw new InvalidArgumentException("{$field} must be a canonical non-negative integer string, got '{$value}'.");
        }

        return $value;
    }

    /** @return numeric-string */
    public static function positiveIntString(string $value, string $field = 'divisor'): string
    {
        $checked = self::nonNegativeIntString($value, $field);
        if ($checked === '0') {
            throw new InvalidArgumentException("{$field} must be strictly positive.");
        }

        return $checked;
    }

    public static function addBounded(int $a, int $b, int $max, string $field = 'sum'): int
    {
        if ($a < 0 || $b < 0 || $a > $max - $b) {
            throw new InvalidArgumentException("Integer overflow in {$field} against cap {$max}.");
        }

        return $a + $b;
    }

    public static function mulBounded(int $a, int $b, int $max, string $field = 'product'): int
    {
        if ($a < 0 || $b < 0) {
            throw new InvalidArgumentException("Negative operand forbidden in {$field}.");
        }
        if ($a === 0 || $b === 0) {
            return 0;
        }
        if ($a > intdiv($max, $b)) {
            throw new InvalidArgumentException("Multiplication overflow in {$field} against cap {$max}.");
        }

        return $a * $b;
    }

    /** @return numeric-string */
    public static function assertMaxCreditsMinor(string $value): string
    {
        $normalized = self::nonNegativeIntString($value, 'credits_minor');
        if (bccomp($normalized, self::MAX_CREDITS_MINOR, 0) > 0) {
            throw new InvalidArgumentException("credits_minor exceeds 10^28 bound: {$normalized}.");
        }

        return $normalized;
    }

    public static function assertMaxProviderCostMicros(int $micros): int
    {
        if ($micros < 0 || $micros > self::MAX_PROVIDER_COST_MICROS) {
            throw new InvalidArgumentException('provider_cost_micros out of [0, '.self::MAX_PROVIDER_COST_MICROS."] bounds: {$micros}.");
        }

        return $micros;
    }

    /** @return numeric-string */
    public static function assertProviderCostAmount30_8(string $amount): string
    {
        if (preg_match('/^(?:0|[1-9][0-9]{0,21})\.[0-9]{8}$/D', $amount) !== 1 || ! is_numeric($amount)) {
            throw new InvalidArgumentException("provider_cost_amount must be canonical NUMERIC(30,8) non-negative string, got '{$amount}'.");
        }
        if (bccomp($amount, self::MAX_PROVIDER_COST_AMOUNT, 8) > 0) {
            throw new InvalidArgumentException("provider_cost_amount exceeds max bound: {$amount}.");
        }

        return $amount;
    }

    /** @return numeric-string */
    public static function ceilDiv(string $numerator, string $denominator): string
    {
        $n = self::nonNegativeIntString($numerator, 'numerator');
        $d = self::positiveIntString($denominator, 'denominator');

        return bcdiv(bcadd($n, bcsub($d, '1', 0), 0), $d, 0);
    }

    /** @return numeric-string */
    public static function ceilMs(string $seconds): string
    {
        if (preg_match('/^[0-9]+(?:\.[0-9]+)?$/D', $seconds) !== 1 || ! is_numeric($seconds)) {
            throw new InvalidArgumentException('Expected non-negative decimal seconds.');
        }

        $point = strpos($seconds, '.');
        $scale = $point === false ? 0 : strlen($seconds) - $point - 1;
        $scaled = bcmul($seconds, '1000', $scale);

        return self::ceilDecimalToInt($scaled);
    }

    /** @return numeric-string */
    public static function assertNumeric38(string $value): string
    {
        $number = self::nonNegativeIntString($value, 'numeric38');
        if (strlen($number) > 38) {
            throw new OverflowException('valuation_numeric38_overflow');
        }

        return $number;
    }

    /** @return numeric-string */
    public static function assertNumeric30Scale8(string $value): string
    {
        if (! is_numeric($value) || preg_match('/^([0-9]+)(?:\.[0-9]{1,8})?$/D', $value, $parts) !== 1) {
            throw new InvalidArgumentException('Expected exact non-negative NUMERIC(30,8).');
        }
        if (strlen($parts[1]) > 22) {
            throw new OverflowException('valuation_numeric30_scale8_overflow');
        }

        return bcadd($value, '0', 8);
    }

    public static function toInt64Checked(string $value): int
    {
        $number = self::nonNegativeIntString($value, 'int64');
        $max = (string) PHP_INT_MAX;
        if (strlen($number) > strlen($max) || (strlen($number) === strlen($max) && strcmp($number, $max) > 0)) {
            throw new OverflowException('valuation_int64_overflow');
        }

        return (int) $number;
    }

    /** @return numeric-string */
    public static function scale8FromMicros(string $micros): string
    {
        return self::assertNumeric30Scale8(bcdiv(self::assertNumeric38($micros), '1000000', 8));
    }

    /** @return numeric-string */
    public static function microsCeilFromScale8(string $amount): string
    {
        return self::ceilDiv(bcmul(self::assertNumeric30Scale8($amount), '100000000', 0), '100');
    }

    /** @return numeric-string */
    public static function microsToAmount30_8(int $micros): string
    {
        self::assertMaxProviderCostMicros($micros);

        return bcdiv((string) $micros, '1000000', 8);
    }

    public static function amount30_8ToMicros(string $amount): int
    {
        $normalized = self::assertProviderCostAmount30_8($amount);
        $micros = bcmul($normalized, '1000000', 0);

        return self::assertMaxProviderCostMicros((int) $micros);
    }

    /**
     * @param  numeric-string  $decimal
     * @return numeric-string
     */
    private static function ceilDecimalToInt(string $decimal): string
    {
        $dotPos = strpos($decimal, '.');
        if ($dotPos === false) {
            return self::nonNegativeIntString($decimal, 'ceil');
        }

        $integerPart = substr($decimal, 0, $dotPos);
        $fractionPart = substr($decimal, $dotPos + 1);
        $normalizedInt = self::nonNegativeIntString(ltrim($integerPart, '0') === '' ? '0' : ltrim($integerPart, '0'), 'ceil');
        if (trim($fractionPart, '0') === '') {
            return $normalizedInt;
        }

        return bcadd($normalizedInt, '1', 0);
    }
}
