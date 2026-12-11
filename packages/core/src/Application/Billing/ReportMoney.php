<?php

declare(strict_types=1);

namespace ControLlm\Application\Billing;

use InvalidArgumentException;
use Packman\Attributes\Api;

/**
 * Presentation helper formatting integer microcurrency to four decimal places.
 */
#[Api(since: '1.0')]
final class ReportMoney
{
    public static function format(int $micros, string $currency): string
    {
        if ($micros < 0 || preg_match('/^[A-Z]{3}$/D', $currency) !== 1) {
            throw new InvalidArgumentException('Invalid reported monetary amount.');
        }
        $rounded = bcdiv(bcadd((string) $micros, '50'), '100', 0);

        return ($currency === 'USD' ? '$' : $currency.' ').bcdiv($rounded, '10000', 4);
    }
}
