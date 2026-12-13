<?php

declare(strict_types=1);

namespace ControLlm\Errors;

use Packman\Attributes\Api;
use Throwable;
use UnexpectedValueException;

/**
 * Thrown when spend aggregation encounters non-zero ledger amounts in currencies without USD conversion.
 */
#[Api(since: '1.0')]
final class CurrencyConversionUnavailableException extends UnexpectedValueException
{
    /**
     * @param  array<string, numeric-string>  $unconvertibleAmounts  Non-zero native amounts keyed by ISO currency code
     * @param  numeric-string  $convertibleUsdMicros  Partial sum of convertible rows in integer microUSD
     */
    public function __construct(
        public readonly array $unconvertibleAmounts,
        public readonly string $convertibleUsdMicros = '0',
        ?string $message = null,
        ?Throwable $previous = null,
    ) {
        $currencies = implode(', ', array_keys($unconvertibleAmounts));

        parent::__construct(
            $message ?? "Unsupported currency '{$currencies}' for USD spend conversion.",
            0,
            $previous,
        );
    }
}
