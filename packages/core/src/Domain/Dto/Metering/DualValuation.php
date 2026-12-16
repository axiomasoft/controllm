<?php

declare(strict_types=1);

namespace ControLlm\Domain\Dto\Metering;

use ControLlm\Application\Metering\MeteringMath;
use ControLlm\Domain\Enums\ConversionMode;
use InvalidArgumentException;
use OverflowException;
use Packman\Attributes\Api;

/**
 * Deterministic dual valuation output combining provider COGS (micros + NUMERIC(30,8)) and AI credits minor units.
 */
#[Api(since: '1.3')]
final readonly class DualValuation
{
    /** @var numeric-string */
    public string $providerCostMicros;

    /** @var numeric-string */
    public string $providerCostAmount30_8;

    public string $providerCurrency;

    /** @var numeric-string|null */
    public ?string $billableCreditsMinor;

    public function __construct(
        public ConversionMode $conversionMode,
        public string $rateCardSnapshotSha256 = '',
        public string $policyId = '',
        public int $policyRevision = 1,
        public string $usageDigest = '',
        public bool $estimated = false,
        string $providerCostMicros = '0',
        ?string $providerCostAmount30_8 = null,
        string $providerCurrency = 'USD',
        ?string $billableCreditsMinor = null,
        public int $creditScale = 4,
        public bool $reconciliationRequired = false,
    ) {
        $micros = MeteringMath::nonNegativeIntString($providerCostMicros, 'providerCostMicros');
        if ($billableCreditsMinor !== null && (! is_numeric($billableCreditsMinor) || preg_match('/^[0-9]{1,38}$/D', $billableCreditsMinor) !== 1)) {
            throw new InvalidArgumentException('Invalid NUMERIC(38,0) credit amount.');
        }
        if ($estimated && (bccomp($micros, (string) MeteringMath::MAX_PROVIDER_COST_MICROS, 0) > 0
            || ($billableCreditsMinor !== null && bccomp($billableCreditsMinor, MeteringMath::MAX_CREDITS_MINOR, 0) > 0))) {
            throw new OverflowException('Valuation exceeds pre-flight limits.');
        }
        if ($this->creditScale < 0 || $this->creditScale > 6) {
            throw new InvalidArgumentException('Invalid valuation credit scale.');
        }

        $exactAmount = new ExactMonetaryAmount(
            $providerCostAmount30_8 ?? bcdiv($micros, '1000000', 8),
            $providerCurrency,
        );
        $this->providerCostMicros = $micros;
        $this->providerCostAmount30_8 = $exactAmount->providerCostAmount;
        $this->providerCurrency = $exactAmount->providerCurrency;
        $this->billableCreditsMinor = $billableCreditsMinor === null ? null : bcadd($billableCreditsMinor, '0', 0);

        if ($estimated && bccomp($this->providerCostAmount30_8, MeteringMath::MAX_PROVIDER_COST_AMOUNT, 8) > 0) {
            throw new OverflowException('Provider amount exceeds pre-flight limits.');
        }
    }
}
