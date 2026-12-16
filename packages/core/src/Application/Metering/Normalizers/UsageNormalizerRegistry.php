<?php

declare(strict_types=1);

namespace ControLlm\Application\Metering\Normalizers;

use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Contracts\Metering\UsageNormalizer;
use ControLlm\Domain\Dto\Metering\AttemptBinding;
use ControLlm\Domain\Dto\Metering\ExactMonetaryAmount;
use ControLlm\Domain\Dto\Metering\ModelSpec;
use ControLlm\Domain\Dto\Metering\NormalizedUsage;
use ControLlm\Domain\Dto\Metering\UsageReceipt;
use ControLlm\Domain\Enums\BillingMode;
use ControLlm\Domain\Enums\ReceiptOutcome;
use InvalidArgumentException;
use JsonException;
use OverflowException;
use Packman\Attributes\Api;

/**
 * Registry dispatching provider usage payloads to built-in or custom {@see UsageNormalizer} implementations.
 */
#[Api(since: '1.3')]
final readonly class UsageNormalizerRegistry
{
    /** @var list<UsageNormalizer> */
    private array $normalizers;

    /** @param list<UsageNormalizer> $extraNormalizers */
    public function __construct(array $extraNormalizers = [])
    {
        $this->normalizers = [
            ...$extraNormalizers,
            new OpenAiUsageNormalizer,
            new GeminiUsageNormalizer,
            new AnthropicUsageNormalizer,
            new AgyCliUsageNormalizer,
            new LoqumVoiceUsageNormalizer,
            new OcrEmbeddingUsageNormalizer,
        ];
    }

    public function forProvider(string $provider): UsageNormalizer
    {
        foreach ($this->normalizers as $normalizer) {
            if ($normalizer->supports($provider)) {
                return $normalizer;
            }
        }

        throw new InvalidArgumentException('Unknown usage provider: '.$provider);
    }

    /** @param array<string, mixed>|string $rawPayload */
    public function normalizeReceipt(array|string $rawPayload, ModelSpec $spec, AttemptBinding $binding): UsageReceipt
    {
        return $this->forProvider($spec->provider)->normalizeReceipt($rawPayload, $spec, $binding);
    }

    /** @param array<string, mixed>|string $rawPayload */
    public static function fromCounters(
        UsageNormalizer $normalizer,
        array|string $rawPayload,
        ModelSpec $spec,
        AttemptBinding $binding,
    ): UsageReceipt {
        if (! $normalizer->supports($spec->provider)) {
            throw new InvalidArgumentException('Normalizer does not support the expected provider.');
        }

        $raw = is_string($rawPayload) ? $rawPayload : CanonicalJson::encode($rawPayload);
        $mode = $normalizer instanceof AgyCliUsageNormalizer ? BillingMode::SubscriptionQuota : $spec->billingMode;

        try {
            $body = CanonicalJson::decodeAssocObject($raw);
            $usageKey = $normalizer instanceof GeminiUsageNormalizer ? 'usageMetadata' : 'usage';
            if ($normalizer instanceof AgyCliUsageNormalizer
                && (($body['status'] ?? null) !== 'SUCCESS'
                    || ($body['finished_reason'] ?? null) === 'print_timeout'
                    || ! isset($body['usage']))) {
                throw new InvalidArgumentException('Invalid CLI result.');
            }
            $counters = array_key_exists($usageKey, $body)
                ? PayloadCounterReader::nestedMap($body, $usageKey)
                : $body;
            $usage = $normalizer->normalize($spec->model, $counters);
        } catch (InvalidArgumentException|JsonException|OverflowException) {
            $usage = new NormalizedUsage(unknown: true, usageConfirmed: false);
        }

        $known = ! $usage->hasUnknownCounters();

        return new UsageReceipt(
            provider: $spec->provider,
            model: $spec->model,
            outcome: $known ? ReceiptOutcome::Success : ReceiptOutcome::Unknown,
            attemptBinding: $binding,
            evidenceSha256: hash('sha256', $raw),
            billingMode: $mode,
            usage: $usage,
            confirmedAmount: $known && $normalizer instanceof AgyCliUsageNormalizer ? new ExactMonetaryAmount('0') : null,
            usageVerified: $known,
        );
    }
}
