<?php

declare(strict_types=1);

namespace ControLlm\Domain\Dto\Metering;

use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Domain\Enums\BillingMode;
use ControLlm\Domain\Enums\ReceiptOutcome;
use InvalidArgumentException;
use Packman\Attributes\Api;
use stdClass;

/**
 * Canonical provider metering receipt bound to a physical attempt and raw evidence SHA-256.
 */
#[Api(since: '1.3')]
final readonly class UsageReceipt
{
    public const string SCHEMA_VERSION = '1.0';

    public string $schemaVersion;

    public ?string $usageDigest;

    public ?string $confirmedProviderCostAmount;

    public function __construct(
        public string $provider,
        public string $model,
        public ReceiptOutcome $outcome,
        public AttemptBinding $attemptBinding,
        public string $evidenceSha256,
        public BillingMode $billingMode = BillingMode::MeteredApi,
        public ?NormalizedUsage $usage = null,
        public ?ExactMonetaryAmount $confirmedAmount = null,
        public bool $usageVerified = false,
        ?string $usageDigest = null,
        public ?string $reason = null,
        public ?string $reportedModel = null,
        public ?string $finishReason = null,
    ) {
        $this->schemaVersion = self::SCHEMA_VERSION;
        $expectedUsageDigest = $usage === null ? null : CanonicalJson::hash($usage->toArray());
        $this->usageDigest = $usageDigest ?? $expectedUsageDigest;

        if (preg_match('/^[a-f0-9]{64}$/D', $evidenceSha256) !== 1
            || ! ModelSpec::validIdentifier($provider, 64)
            || ! ModelSpec::validIdentifier($model, 128)
            || $this->usageDigest !== $expectedUsageDigest
            || ($usageVerified && $usage === null)) {
            throw new InvalidArgumentException('Invalid provider receipt.');
        }

        self::assertOptionalText($reason, 256);
        self::assertOptionalText($reportedModel, 128);
        self::assertOptionalText($finishReason, 64);
        $this->confirmedProviderCostAmount = $confirmedAmount?->providerCostAmount;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $optional = [];
        if ($this->reason !== null) {
            $optional['reason'] = $this->reason;
        }
        if ($this->reportedModel !== null) {
            $optional['reported_model'] = $this->reportedModel;
        }
        if ($this->finishReason !== null) {
            $optional['finish_reason'] = $this->finishReason;
        }

        return [
            'schema_version' => $this->schemaVersion,
            'provider' => $this->provider,
            'model' => $this->model,
            'billing_mode' => $this->billingMode->value,
            'outcome' => $this->outcome->value,
            'confirmed_amount' => $this->confirmedAmount?->toArray(),
            'usage_verified' => $this->usageVerified,
            'usage' => $this->usage?->toArray(),
            'attempt_binding' => $this->attemptBinding->toArray(),
            'evidence_sha256' => $this->evidenceSha256,
            'usage_digest' => $this->usageDigest,
        ] + $optional;
    }

    /** @param array<string, mixed> $fields */
    public static function fromArray(array $fields): self
    {
        $required = [
            'schema_version',
            'provider',
            'model',
            'billing_mode',
            'outcome',
            'confirmed_amount',
            'usage_verified',
            'usage',
            'attempt_binding',
            'evidence_sha256',
            'usage_digest',
        ];
        if (array_diff($required, array_keys($fields)) !== []
            || array_diff(array_keys($fields), [...$required, 'reason', 'reported_model', 'finish_reason']) !== []
            || $fields['schema_version'] !== self::SCHEMA_VERSION
            || ! is_string($fields['provider'])
            || ! is_string($fields['model'])
            || ! is_string($fields['evidence_sha256'])
            || ! is_string($fields['billing_mode'])
            || ($mode = BillingMode::tryFrom($fields['billing_mode'])) === null
            || ! is_string($fields['outcome'])
            || ($outcome = ReceiptOutcome::tryFrom($fields['outcome'])) === null
            || ! is_bool($fields['usage_verified'])
            || ! is_array($fields['attempt_binding'])) {
            throw new InvalidArgumentException('Invalid provider receipt fields.');
        }

        $amount = $fields['confirmed_amount'];
        $usage = $fields['usage'];
        $usageDigest = $fields['usage_digest'];
        if (($amount !== null && ! is_array($amount))
            || ($usage !== null && ! is_array($usage))
            || ($usage === null ? $usageDigest !== null : ! is_string($usageDigest))) {
            throw new InvalidArgumentException('Invalid provider receipt amount or usage.');
        }

        return new self(
            provider: $fields['provider'],
            model: $fields['model'],
            outcome: $outcome,
            attemptBinding: AttemptBinding::fromArray($fields['attempt_binding']),
            evidenceSha256: $fields['evidence_sha256'],
            billingMode: $mode,
            usage: $usage === null ? null : NormalizedUsage::fromArray($usage),
            confirmedAmount: $amount === null ? null : ExactMonetaryAmount::fromArray($amount),
            usageVerified: $fields['usage_verified'],
            usageDigest: $usageDigest,
            reason: self::optionalText($fields, 'reason'),
            reportedModel: self::optionalText($fields, 'reported_model'),
            finishReason: self::optionalText($fields, 'finish_reason'),
        );
    }

    public function json(): string
    {
        return CanonicalJson::encode($this->toArray());
    }

    public static function restore(string $json): self
    {
        $fields = CanonicalJson::decodeAssocObject($json);
        $object = CanonicalJson::decodeObject($json);
        if (($object->usage ?? null) instanceof stdClass
            && property_exists($object->usage, 'attribution')
            && ! $object->usage->attribution instanceof stdClass) {
            throw new InvalidArgumentException('Expected attribution object.');
        }

        return self::fromArray($fields);
    }

    private static function assertOptionalText(?string $value, int $maxLength): void
    {
        if ($value !== null && $value !== '' && ! ModelSpec::validIdentifier($value, $maxLength)) {
            throw new InvalidArgumentException('Invalid receipt text field.');
        }
    }

    /** @param array<string, mixed> $fields */
    private static function optionalText(array $fields, string $key): ?string
    {
        $value = $fields[$key] ?? null;
        if ($value !== null && ! is_string($value)) {
            throw new InvalidArgumentException('Invalid receipt field: '.$key);
        }

        return $value;
    }
}
