<?php

declare(strict_types=1);

namespace ControLlm\Domain\Dto\Metering;

use ControLlm\Application\Metering\MeteringMath;
use ControLlm\Domain\Enums\ConversionMode;
use InvalidArgumentException;
use Packman\Attributes\Api;

/**
 * Immutable 3-mode AI credit conversion policy pinned to a signed rate card snapshot.
 */
#[Api(since: '1.3')]
final readonly class CreditPolicy
{
    public function __construct(
        public string $policyId,
        public int $policyRevision,
        public ConversionMode $conversionMode,
        public int $creditScale = 4,
        public ?int $referenceCostMicrosPerCredit = null,
        public ?int $marginBps = null,
        public ?int $creditPriceMicros = null,
        public ?int $markupBps = null,
        public ?ExplicitModelWeights $explicitWeights = null,
        public ?int $fallbackCreditPriceMicros = null,
        public ?int $fallbackMarkupBps = null,
    ) {
        if ($this->policyId === '' || $this->policyRevision < 1) {
            throw new InvalidArgumentException('CreditPolicy requires non-empty policyId and policyRevision >= 1.');
        }
        if ($this->creditScale < 0 || $this->creditScale > 6) {
            throw new InvalidArgumentException('Invalid credit policy scale.');
        }

        $anchor = $this->referenceCostMicrosPerCredit !== null || $this->marginBps !== null;
        $multiplier = $this->creditPriceMicros !== null || $this->markupBps !== null;
        $weights = $this->explicitWeights !== null
            || $this->fallbackCreditPriceMicros !== null
            || $this->fallbackMarkupBps !== null;

        $valid = match ($this->conversionMode) {
            ConversionMode::ReferenceModelAnchor => ! $multiplier && ! $weights
                && self::isPrice($this->referenceCostMicrosPerCredit)
                && $this->marginBps !== null
                && $this->marginBps >= 10_000
                && $this->marginBps <= 1_000_000,
            ConversionMode::CostMultiplier => ! $anchor && ! $weights
                && self::isPrice($this->creditPriceMicros)
                && self::isMarkup($this->markupBps),
            ConversionMode::ExplicitPerModelWeights => ! $anchor && ! $multiplier
                && $this->explicitWeights !== null
                && (($this->fallbackCreditPriceMicros === null && $this->fallbackMarkupBps === null)
                    || (self::isPrice($this->fallbackCreditPriceMicros) && self::isMarkup($this->fallbackMarkupBps))),
        };

        if (! $valid) {
            throw new InvalidArgumentException('Invalid fields for credit conversion mode '.$this->conversionMode->value.'.');
        }
    }

    public function markupMultiplierBps(): int
    {
        return 10_000 + ($this->markupBps ?? throw new InvalidArgumentException('A cost multiplier policy is required.'));
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'version' => $this->policyRevision,
            'conversion_mode' => $this->conversionMode->value,
            'credit_scale' => $this->creditScale,
        ] + match ($this->conversionMode) {
            ConversionMode::ReferenceModelAnchor => [
                'reference_cost_micros_per_credit' => $this->referenceCostMicrosPerCredit,
                'margin_bps' => $this->marginBps,
            ],
            ConversionMode::CostMultiplier => [
                'credit_price_micros' => $this->creditPriceMicros,
                'markup_bps' => $this->markupBps,
            ],
            ConversionMode::ExplicitPerModelWeights => [
                'explicit_weights' => $this->explicitWeights?->toArray(),
                'cost_multiplier_fallback' => $this->fallbackCreditPriceMicros === null ? null : [
                    'credit_price_micros' => $this->fallbackCreditPriceMicros,
                    'markup_bps' => $this->fallbackMarkupBps,
                ],
            ],
        };
    }

    /** @param array<array-key, mixed> $fields */
    public static function fromArray(array $fields): self
    {
        $mode = is_string($fields['conversion_mode'] ?? null) ? ConversionMode::tryFrom($fields['conversion_mode']) : null;
        if ($mode === null || ! is_int($fields['version'] ?? null) || ! is_int($fields['credit_scale'] ?? null)) {
            throw new InvalidArgumentException('Invalid credit policy.');
        }

        $variantFields = match ($mode) {
            ConversionMode::ReferenceModelAnchor => ['reference_cost_micros_per_credit', 'margin_bps'],
            ConversionMode::CostMultiplier => ['credit_price_micros', 'markup_bps'],
            ConversionMode::ExplicitPerModelWeights => ['explicit_weights', 'cost_multiplier_fallback'],
        };

        if (array_diff(array_keys($fields), ['version', 'conversion_mode', 'credit_scale', ...$variantFields]) !== []) {
            throw new InvalidArgumentException('Unexpected credit policy field.');
        }

        $weights = $fields['explicit_weights'] ?? null;
        $fallback = $fields['cost_multiplier_fallback'] ?? null;
        if ($weights !== null && ! is_array($weights)) {
            throw new InvalidArgumentException('Invalid explicit weights.');
        }
        if ($fallback !== null && (! is_array($fallback) || count($fallback) !== 2
            || ! is_int($fallback['credit_price_micros'] ?? null) || ! is_int($fallback['markup_bps'] ?? null))) {
            throw new InvalidArgumentException('Invalid cost multiplier fallback.');
        }

        return new self(
            policyId: $mode->value,
            policyRevision: $fields['version'],
            conversionMode: $mode,
            creditScale: $fields['credit_scale'],
            referenceCostMicrosPerCredit: self::readInt($fields, 'reference_cost_micros_per_credit'),
            marginBps: self::readInt($fields, 'margin_bps'),
            creditPriceMicros: self::readInt($fields, 'credit_price_micros'),
            markupBps: self::readInt($fields, 'markup_bps'),
            explicitWeights: $weights === null ? null : ExplicitModelWeights::fromArray($weights),
            fallbackCreditPriceMicros: is_array($fallback) ? $fallback['credit_price_micros'] : null,
            fallbackMarkupBps: is_array($fallback) ? $fallback['markup_bps'] : null,
        );
    }

    private static function isPrice(?int $price): bool
    {
        return $price !== null && $price >= 1 && $price <= MeteringMath::MAX_COUNTER;
    }

    private static function isMarkup(?int $markup): bool
    {
        return $markup !== null && $markup >= 0 && $markup <= 100_000;
    }

    /** @param array<array-key, mixed> $fields */
    private static function readInt(array $fields, string $key): ?int
    {
        if (! array_key_exists($key, $fields)) {
            return null;
        }
        if (! is_int($fields[$key])) {
            throw new InvalidArgumentException('Invalid credit policy integer: '.$key);
        }

        return $fields[$key];
    }
}
