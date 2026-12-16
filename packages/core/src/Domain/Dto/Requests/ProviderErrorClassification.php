<?php

declare(strict_types=1);

namespace ControLlm\Domain\Dto\Requests;

use ControLlm\Domain\Enums\ProviderErrorCode;
use ControLlm\Domain\Enums\ProviderErrorKind;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Packman\Attributes\Api;

/**
 * Structured HTTP error classification for FinOps / routing / failover orchestration (P2.4).
 */
#[Api(since: '1.0')]
final readonly class ProviderErrorClassification
{
    private const int MAX_RETRY_AFTER_SECONDS = 86_400;

    public function __construct(
        public ProviderErrorKind $kind,
        public ?string $providerCode = null,
        public ?int $retryAfterSeconds = null,
        public bool $pauseBillingGroup = false,
        public bool $shouldFailFast = false,
        public ?ProviderErrorCode $errorCode = null,
    ) {
        if ($retryAfterSeconds !== null && $retryAfterSeconds < 0) {
            throw new InvalidArgumentException('Retry-After seconds must be non-negative.');
        }
    }

    public function resolvedErrorCode(): ?ProviderErrorCode
    {
        return $this->errorCode ?? ProviderErrorCode::tryFromSignal($this->providerCode);
    }

    /**
     * Parses RFC 9110 Retry-After (delta-seconds or HTTP-date) from HTTP response headers.
     *
     * @param  array<string, string|list<string>>  $headers
     */
    public static function parseRetryAfterSeconds(array $headers, ?int $nowTimestamp = null): ?int
    {
        $raw = null;
        foreach ($headers as $name => $value) {
            if (strtolower($name) === 'retry-after') {
                $raw = is_array($value) ? ($value[0] ?? null) : $value;
                break;
            }
        }
        if (! is_string($raw)) {
            return null;
        }
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }
        if (preg_match('/^\d{1,7}$/D', $trimmed) === 1) {
            return min(self::MAX_RETRY_AFTER_SECONDS, (int) $trimmed);
        }

        $utc = new DateTimeZone('UTC');
        $parsed = null;
        foreach (['!D, d M Y H:i:s \G\M\T', '!l, d-M-y H:i:s \G\M\T', '!D M j H:i:s Y'] as $format) {
            $candidate = $format === '!D M j H:i:s Y'
                ? (preg_replace('/\s+/', ' ', $trimmed) ?? $trimmed)
                : $trimmed;
            $dt = DateTimeImmutable::createFromFormat($format, $candidate, $utc);
            $errors = DateTimeImmutable::getLastErrors();
            if ($dt instanceof DateTimeImmutable
                && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
                $parsed = $dt;
                break;
            }
        }
        if ($parsed === null) {
            return null;
        }
        $now = $nowTimestamp ?? time();

        return min(self::MAX_RETRY_AFTER_SECONDS, max(0, $parsed->getTimestamp() - $now));
    }
}
