<?php

declare(strict_types=1);

namespace ControLlm\Application\Billing;

use ControLlm\Domain\Dto\Requests\CostMath;
use ControLlm\Domain\Dto\Requests\FinancialAmount;
use InvalidArgumentException;
use Packman\Attributes\Internal;

/**
 * Exact single-rounding USD/RUB currency conversion utilities using BCMath (zero floats).
 *
 * @internal
 */
#[Internal]
final class UsdCurrencyConverter
{
    private const string MICROS_PER_USD = '1000000';

    private const string SCALE_8_FACTOR = '100000000';

    /**
     * @return numeric-string|null
     */
    public static function formatRate(float $usdToRubRate): ?string
    {
        if (! is_finite($usdToRubRate) || $usdToRubRate <= 0.0) {
            return null;
        }

        $formatted = rtrim(rtrim(sprintf('%.8F', $usdToRubRate), '0'), '.');
        if ($formatted === '' || $formatted === '-0') {
            return null;
        }

        return self::parseRateString($formatted);
    }

    /**
     * @return numeric-string|null
     */
    public static function parseRateString(?string $rate): ?string
    {
        if ($rate === null) {
            return null;
        }

        $trimmed = trim($rate);
        if ($trimmed === '') {
            return null;
        }

        try {
            $normalized = FinancialAmount::normalize($trimmed);
        } catch (InvalidArgumentException) {
            return null;
        }

        return bccomp($normalized, '0', 8) > 0 ? $normalized : null;
    }

    /**
     * Converts a non-negative amount in `$currency` directly to integer microUSD string
     * with a single rational rounding step (HALF_EVEN for settled amounts, CEIL for reservation bounds).
     *
     * @param  numeric-string  $amount
     * @return numeric-string|null
     */
    public static function toUsdMicros(string $amount, string $currency, float|string $usdToRubRate, bool $ceil = false): ?string
    {
        $normalized = FinancialAmount::normalize($amount);
        $code = strtoupper(trim($currency));

        if ($code === 'USD') {
            $scaled = bcmul($normalized, self::MICROS_PER_USD, 8);

            return $ceil
                ? CostMath::divideCeilStr($scaled, '1')
                : (string) CostMath::divideHalfEvenInt($scaled, '1');
        }

        if ($code === 'RUB') {
            $rateStr = is_string($usdToRubRate)
                ? self::parseRateString($usdToRubRate)
                : self::formatRate($usdToRubRate);
            if ($rateStr === null) {
                return null;
            }

            $numerator = bcmul($normalized, self::MICROS_PER_USD, 8);

            return $ceil
                ? CostMath::divideCeilStr($numerator, $rateStr)
                : (string) CostMath::divideHalfEvenInt($numerator, $rateStr);
        }

        return null;
    }

    /**
     * Converts a non-negative amount in `$currency` to exact numeric(24,8) USD using HALF_EVEN rounding.
     *
     * @param  numeric-string  $amount
     * @return numeric-string|null
     */
    public static function toUsdDecimal(string $amount, string $currency, float|string $usdToRubRate): ?string
    {
        $normalized = FinancialAmount::normalize($amount);
        $code = strtoupper(trim($currency));

        if ($code === 'USD') {
            return $normalized;
        }

        if ($code === 'RUB') {
            $rateStr = is_string($usdToRubRate)
                ? self::parseRateString($usdToRubRate)
                : self::formatRate($usdToRubRate);
            if ($rateStr === null) {
                return null;
            }

            $scaledUnits = self::divideHalfEvenStr(bcmul($normalized, self::SCALE_8_FACTOR, 8), $rateStr);

            return FinancialAmount::normalize(bcdiv($scaledUnits, self::SCALE_8_FACTOR, 8));
        }

        return null;
    }

    /**
     * Exact banker's rounding (HALF_EVEN) of `$numerator / $denominator` to integer string.
     *
     * @param  numeric-string  $numerator
     * @param  numeric-string  $denominator
     * @return numeric-string
     */
    private static function divideHalfEvenStr(string $numerator, string $denominator): string
    {
        $scale = max(self::decimalScale($numerator), self::decimalScale($denominator));
        $scaleFactor = bcpow('10', (string) $scale, 0);

        $scaledNum = bcmul($numerator, $scaleFactor, 0);
        $scaledDen = bcmul($denominator, $scaleFactor, 0);

        $quotient = bcdiv($scaledNum, $scaledDen, 0);
        $remainder = bcmod($scaledNum, $scaledDen, 0);
        $twiceRem = bcmul($remainder, '2', 0);
        $cmp = bccomp($twiceRem, $scaledDen, 0);

        if ($cmp > 0 || ($cmp === 0 && bcmod($quotient, '2', 0) === '1')) {
            $quotient = bcadd($quotient, '1', 0);
        }

        return $quotient;
    }

    private static function decimalScale(string $value): int
    {
        $dotPos = strpos($value, '.');

        return $dotPos === false ? 0 : strlen($value) - $dotPos - 1;
    }
}
