<?php

declare(strict_types=1);

namespace ControLlm\Domain\Dto\Metering;

use ControLlm\Application\Metering\MeteringMath;
use InvalidArgumentException;
use Packman\Attributes\Api;

/**
 * Exact non-negative monetary amount represented as canonical decimal string (zero float math).
 */
#[Api(since: '1.3')]
final readonly class ExactMonetaryAmount
{
    /** @var numeric-string */
    public string $amount;

    public string $currency;

    public string $providerCurrency;

    /** @var numeric-string */
    public string $providerCostAmount;

    /** @var int|numeric-string */
    public int|string $providerCostMicros;

    /** @var numeric-string */
    public string $creditsMinor;

    public function __construct(
        ?string $amount = null,
        string $currency = 'USD',
        public int $scale = 8,
        ?string $providerCurrency = null,
        ?int $providerCostMicros = null,
        public int $creditScale = 0,
        string $creditsMinor = '0',
        ?string $providerCostAmount = null,
    ) {
        $this->providerCurrency = $this->currency = $providerCurrency ?? $currency;
        if (preg_match('/^[A-Z]{3}$/D', $this->providerCurrency) !== 1 || $scale < 0 || $scale > 8) {
            throw new InvalidArgumentException('Invalid monetary currency or scale.');
        }
        if ($creditScale < 0 || $creditScale > 12) {
            throw new InvalidArgumentException('Invalid credit scale.');
        }
        if ($providerCostMicros !== null) {
            MeteringMath::assertMaxProviderCostMicros($providerCostMicros);
        }
        $value = $amount ?? $providerCostAmount ?? MeteringMath::microsToAmount30_8($providerCostMicros ?? 0);
        $this->amount = self::normalize($value, $scale);
        $this->providerCostAmount = bcadd($this->amount, '0', 8);
        $this->providerCostMicros = $providerCostMicros ?? self::deriveMicros($this->providerCostAmount);
        $this->creditsMinor = MeteringMath::assertMaxCreditsMinor($creditsMinor);
    }

    /** @param array<array-key, mixed> $fields */
    public static function fromArray(array $fields): self
    {
        if (count($fields) !== 3
            || ! is_string($fields['amount'] ?? null)
            || ! is_string($fields['currency'] ?? null)
            || ! is_int($fields['scale'] ?? null)) {
            throw new InvalidArgumentException('Invalid monetary amount object.');
        }

        return new self($fields['amount'], $fields['currency'], $fields['scale']);
    }

    /** @return array{amount: numeric-string, currency: string, scale: int} */
    public function toArray(): array
    {
        return ['amount' => $this->amount, 'currency' => $this->currency, 'scale' => $this->scale];
    }

    /**
     * @param  numeric-string  $amount
     * @return int|numeric-string
     */
    private static function deriveMicros(string $amount): int|string
    {
        $micros = bcmul($amount, '1000000', 0);

        return bccomp($micros, (string) PHP_INT_MAX, 0) <= 0 ? (int) $micros : $micros;
    }

    /** @return numeric-string */
    private static function normalize(string $amount, int $scale): string
    {
        if (preg_match('/^[0-9]{1,22}(?:\.[0-9]{1,8})?$/D', $amount) !== 1 || ! is_numeric($amount)) {
            throw new InvalidArgumentException('Invalid NUMERIC(30,8) monetary amount.');
        }

        return bcadd($amount, '0', $scale);
    }
}
