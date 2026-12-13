<?php

declare(strict_types=1);

namespace ControLlm\Application\Providers;

use ControLlm\Application\Execution\AssetRecoveryPolicy;
use ControLlm\Contracts\Execution\HeaderAwareReceiptPolicy;
use ControLlm\Contracts\Execution\HttpErrorClassifier;
use ControLlm\Domain\Dto\Cache\ContextCacheKey;
use ControLlm\Domain\Dto\Cache\FileAssetKey;
use ControLlm\Domain\Dto\Cache\ProviderFileAsset;
use ControLlm\Domain\Dto\Requests\ProviderErrorClassification;
use ControLlm\Domain\Dto\Requests\ProviderUsage;
use ControLlm\Domain\Dto\Requests\ReceiptAssessment;
use ControLlm\Domain\Dto\Requests\VerifiedReceipt;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Domain\Enums\ProviderErrorCode;
use ControLlm\Domain\Enums\ProviderErrorKind;
use ControLlm\Domain\Enums\ReceiptOutcome;
use ControLlm\Errors\OperationDenied;
use JsonException;
use Override;
use Packman\Attributes\Api;
use Psr\Log\LoggerInterface;

/**
 * Response assessment policy for OpenAI and OpenAI-compatible HTTP endpoints.
 */
#[Api(since: '1.0')]
final readonly class OpenAiReceiptPolicy implements AssetRecoveryPolicy, HeaderAwareReceiptPolicy, HttpErrorClassifier
{
    public function __construct(
        private ?LoggerInterface $logger = null,
    ) {}

    #[Override]
    public function assess(OperationPurpose $purpose, int $status, string $body): ReceiptAssessment
    {
        return $this->assessWithHeaders($purpose, $status, $body, []);
    }

    #[Override]
    public function assessWithHeaders(OperationPurpose $purpose, int $status, string $body, array $headers): ReceiptAssessment
    {
        $contentType = self::normalizedContentType($headers);
        $decoded = null;
        if ($body !== '') {
            try {
                $parsed = json_decode($body, associative: true, depth: 64, flags: JSON_THROW_ON_ERROR);
                if (is_array($parsed)) {
                    $decoded = $parsed;
                }
            } catch (JsonException) {
                if ($status >= 200 && $status < 300) {
                    if ($purpose !== OperationPurpose::Lookup || ! self::isValidJsonlBody($body, $contentType)) {
                        $this->logDiagnostic('openai_malformed_json_2xx', $purpose, $status, $headers);

                        return new ReceiptAssessment(
                            outcome: ReceiptOutcome::Unknown,
                            cost: null,
                            policyEvidence: 'openai/1:malformed_json_body',
                            usage: new ProviderUsage(0, 0, 0, 0, 0, true),
                        );
                    }
                }
            }
        }

        if ($status >= 200 && $status < 300) {
            if ($purpose === OperationPurpose::Lookup) {
                if (trim($body) === '') {
                    return new ReceiptAssessment(
                        outcome: ReceiptOutcome::Unknown,
                        cost: null,
                        policyEvidence: 'openai/1:empty_success_body',
                        usage: new ProviderUsage(0, 0, 0, 0, 0, true),
                    );
                }

                if ($decoded !== null) {
                    if ($decoded === [] || array_is_list($decoded)) {
                        return new ReceiptAssessment(
                            outcome: ReceiptOutcome::Unknown,
                            cost: null,
                            policyEvidence: 'openai/2:invalid_lookup_body',
                            usage: new ProviderUsage(0, 0, 0, 0, 0, true),
                        );
                    }

                    $hasCustomId = is_string($decoded['custom_id'] ?? null) && $decoded['custom_id'] !== '';
                    if (! $hasCustomId && is_array($decoded['error'] ?? null)) {
                        $code = is_string($decoded['error']['code'] ?? null) && $decoded['error']['code'] !== ''
                            ? $decoded['error']['code']
                            : 'provider_error_envelope';

                        return new ReceiptAssessment(ReceiptOutcome::BilledError, null, 'openai/1:'.$code);
                    }

                    $hasId = is_string($decoded['id'] ?? null) && $decoded['id'] !== '';
                    if (! $hasId && ! $hasCustomId && ! self::isDownloadContentType($contentType)) {
                        return new ReceiptAssessment(
                            outcome: ReceiptOutcome::Unknown,
                            cost: null,
                            policyEvidence: 'openai/2:invalid_lookup_body',
                            usage: new ProviderUsage(0, 0, 0, 0, 0, true),
                        );
                    }

                    return new ReceiptAssessment(
                        outcome: ReceiptOutcome::Success,
                        cost: '0',
                        policyEvidence: 'openai/2:lookup',
                        usage: new ProviderUsage(0, 0, 0, 0, 0, false),
                    );
                }

                if (! self::isValidJsonlBody($body, $contentType)) {
                    return new ReceiptAssessment(
                        outcome: ReceiptOutcome::Unknown,
                        cost: null,
                        policyEvidence: 'openai/2:invalid_lookup_body',
                        usage: new ProviderUsage(0, 0, 0, 0, 0, true),
                    );
                }

                return new ReceiptAssessment(
                    outcome: ReceiptOutcome::Success,
                    cost: '0',
                    policyEvidence: 'openai/2:lookup_jsonl',
                    usage: new ProviderUsage(0, 0, 0, 0, 0, false),
                );
            }

            if ($decoded === null) {
                return new ReceiptAssessment(ReceiptOutcome::Unknown, null, 'openai/1:empty_success_body');
            }

            if (is_array($decoded['error'] ?? null)) {
                $code = is_string($decoded['error']['code'] ?? null) && $decoded['error']['code'] !== ''
                    ? $decoded['error']['code']
                    : 'provider_error_envelope';

                return new ReceiptAssessment(ReceiptOutcome::BilledError, null, 'openai/1:'.$code);
            }

            if ($purpose === OperationPurpose::FileUpload || $purpose === OperationPurpose::Delete) {
                $delete = $purpose === OperationPurpose::Delete;
                $fileId = $decoded['id'] ?? null;
                if (! is_string($fileId) || preg_match('/^file-[a-zA-Z0-9_-]+$/D', $fileId) !== 1
                    || ($decoded['object'] ?? 'file') !== 'file'
                    || ($decoded['deleted'] ?? false) !== $delete) {
                    return new ReceiptAssessment(ReceiptOutcome::Unknown, null, $delete
                        ? 'openai/1:file_delete_unconfirmed'
                        : 'openai/2:invalid_file_upload');
                }

                return new ReceiptAssessment(
                    outcome: ReceiptOutcome::Success,
                    cost: '0',
                    policyEvidence: $delete ? 'openai/2:file_deleted' : 'openai/2:file_uploaded',
                    usage: new ProviderUsage(0, 0, 0, 0, 0, false),
                );
            }

            if ($purpose === OperationPurpose::InputTokenCount) {
                $count = $decoded['input_tokens'] ?? null;
                if (($decoded['object'] ?? 'response.input_tokens') !== 'response.input_tokens'
                    || ! is_int($count) || $count < 0 || $count > 1_000_000_000) {
                    return new ReceiptAssessment(ReceiptOutcome::Unknown, null, 'openai/2:invalid_input_token_count');
                }

                return new ReceiptAssessment(
                    outcome: ReceiptOutcome::Success,
                    cost: '0',
                    policyEvidence: 'openai/2:input_token_count',
                    usage: new ProviderUsage(0, 0, 0, 0, 0, false),
                );
            }

            $model = is_string($decoded['model'] ?? null) && preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._\/:+-]{0,127}$/D', $decoded['model']) === 1
                ? $decoded['model']
                : null;

            /** @var array<string, mixed> $decodedMap */
            $decodedMap = $decoded;
            $usage = $this->extractUsage($decodedMap);
            if (isset($decoded['usage']) && $usage === null) {
                return new ReceiptAssessment(ReceiptOutcome::Unknown, null, 'openai/2:invalid_usage');
            }

            return new ReceiptAssessment(
                outcome: ReceiptOutcome::Success,
                cost: null,
                policyEvidence: 'openai/1:http_2xx',
                usage: $usage,
                resolvedModelVersion: $model,
                finishReason: $this->finishReason($decodedMap),
            );
        }

        if ($status === 404 && $purpose === OperationPurpose::Lookup) {
            return new ReceiptAssessment(
                outcome: ReceiptOutcome::NonbillableRetry,
                cost: '0',
                policyEvidence: 'openai/2:lookup_not_found',
                usage: new ProviderUsage(0, 0, 0, 0, 0, false),
            );
        }

        if (in_array($status, [400, 401, 403, 404, 422], true)) {
            return new ReceiptAssessment(
                outcome: ReceiptOutcome::BilledError,
                cost: '0',
                policyEvidence: 'openai/1:http_'.$status.'_client_rejected',
                usage: new ProviderUsage(0, 0, 0, 0, 0, false),
            );
        }

        if (in_array($status, [402, 429, 503], true)) {
            $classification = $this->classifyHttpError($status, $body, $headers);
            $retry = in_array($classification->kind, [ProviderErrorKind::TransientRateLimit, ProviderErrorKind::ServiceUnavailable], true);

            return new ReceiptAssessment(
                outcome: $retry ? ReceiptOutcome::NonbillableRetry : ReceiptOutcome::BilledError,
                cost: '0',
                policyEvidence: 'openai/2:http_'.$status.'_'.$classification->kind->value,
                usage: new ProviderUsage(0, 0, 0, 0, 0, false),
                retryAfterSeconds: $classification->retryAfterSeconds,
            );
        }

        if ($status === 408 || $status === 409 || $status >= 500) {
            $this->logDiagnostic('openai_transient_or_ambiguous_status', $purpose, $status, $headers);

            return new ReceiptAssessment(
                outcome: ReceiptOutcome::Unknown,
                cost: null,
                policyEvidence: 'openai/1:http_'.$status,
                usage: new ProviderUsage(0, 0, 0, 0, 0, true),
            );
        }

        if ($status >= 400) {
            $error = is_array($decoded['error'] ?? null) ? $decoded['error'] : null;
            $code = is_array($error) && is_string($error['code'] ?? null) && $error['code'] !== ''
                ? $error['code']
                : 'http_'.$status;

            return new ReceiptAssessment(ReceiptOutcome::NonbillableRetry, '0', 'openai/1:'.$code);
        }

        return new ReceiptAssessment(ReceiptOutcome::Unknown, null, 'openai/1:unexpected_http_'.$status);
    }

    #[Override]
    public function assetMetadata(FileAssetKey|ContextCacheKey $key, VerifiedReceipt $receipt): ProviderFileAsset
    {
        if (! $key instanceof FileAssetKey) {
            throw new OperationDenied('openai_explicit_cache_metadata_unsupported');
        }

        $decoded = json_decode($receipt->body, associative: true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($decoded) || ! is_string($decoded['id'] ?? null) || $decoded['id'] === '') {
            throw new OperationDenied('openai_missing_file_id');
        }

        $fileId = $decoded['id'];
        $uri = str_starts_with($fileId, 'openai://') ? $fileId : 'openai://files/'.$fileId;
        $expiresAtUnix = is_int($decoded['expires_at'] ?? null)
            ? $decoded['expires_at']
            : (time() + 86400 * 30);
        $expiresAt = gmdate('Y-m-d\TH:i:s\Z', $expiresAtUnix);
        $rawStatus = is_string($decoded['status'] ?? null) ? strtolower($decoded['status']) : 'processed';
        $state = match (($decoded['deleted'] ?? false) === true ? 'deleted' : $rawStatus) {
            'uploaded', 'pending', 'processing' => 'PROCESSING',
            'error', 'failed', 'deleted' => 'FAILED',
            default => 'ACTIVE',
        };
        $bytes = is_int($decoded['bytes'] ?? null) && $decoded['bytes'] > 0 ? $decoded['bytes'] : null;

        return new ProviderFileAsset(
            key: $key,
            uri: $uri,
            state: $state,
            expiresAt: $expiresAt,
            fileSizeBytes: $bytes,
        );
    }

    #[Override]
    public function assetResource(VerifiedReceipt $receipt): string
    {
        $decoded = json_decode($receipt->body, associative: true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($decoded) || ! is_string($decoded['id'] ?? null) || $decoded['id'] === '') {
            throw new OperationDenied('openai_missing_file_id');
        }

        return 'openai://files/'.$decoded['id'];
    }

    /** @param array<string, mixed> $decoded */
    private function extractUsage(array $decoded): ?ProviderUsage
    {
        $usage = $decoded['usage'] ?? null;
        if (! is_array($usage)) {
            return null;
        }

        $input = $usage['input_tokens'] ?? $usage['prompt_tokens'] ?? null;
        $output = $usage['output_tokens'] ?? $usage['completion_tokens'] ?? null;
        $inputDetails = $usage['input_tokens_details'] ?? $usage['prompt_tokens_details'] ?? [];
        $outputDetails = $usage['output_tokens_details'] ?? $usage['completion_tokens_details'] ?? [];
        if (! is_array($inputDetails) || ! is_array($outputDetails)) {
            return null;
        }

        $cached = $inputDetails['cached_tokens'] ?? 0;
        $thoughts = $outputDetails['reasoning_tokens'] ?? 0;
        $writes = $inputDetails['cache_write_tokens'] ?? null;
        $writeDetails = is_int($writes)
            ? ($inputDetails['cache_write_tokens_details'] ?? [])
            : ($writes ?? $inputDetails['cache_write_tokens_details'] ?? []);
        if (! is_array($writeDetails)) {
            return null;
        }

        $short = $writeDetails['ttl_30m_tokens'] ?? 0;
        $long = $writeDetails['ttl_12h_tokens'] ?? 0;
        if (! is_int($input) || ! is_int($output) || ! is_int($cached)
            || ! is_int($thoughts) || ! is_int($short) || ! is_int($long)
            || min($input, $output, $cached, $thoughts, $short, $long) < 0
            || max($input, $output, $cached, $thoughts, $short, $long) > 1_000_000_000
            || (is_int($writes) && $writes !== $short + $long)
            || $cached + $short + $long > $input || $thoughts > $output) {
            return null;
        }

        return new ProviderUsage(
            uncachedInput: $input - $cached - $short - $long,
            cachedInput: $cached,
            output: $output - $thoughts,
            thinking: $thoughts,
            cacheStorageTokenHours: 0,
            unknown: false,
            cacheWrite30m: $short,
            cacheWrite12h: $long,
        );
    }

    /** @param array<string, mixed> $decoded */
    private function finishReason(array $decoded): ?string
    {
        if (($decoded['object'] ?? null) === 'response' || is_array($decoded['output'] ?? null)) {
            if (($decoded['status'] ?? null) === 'incomplete') {
                $details = $decoded['incomplete_details'] ?? null;

                return match (is_array($details) ? ($details['reason'] ?? null) : null) {
                    'max_output_tokens' => 'MAX_TOKENS',
                    'content_filter' => 'SAFETY',
                    default => null,
                };
            }

            if (($decoded['status'] ?? null) !== 'completed') {
                return null;
            }

            $output = $decoded['output'] ?? null;
            if (is_array($output)) {
                foreach ($output as $item) {
                    $content = is_array($item) ? ($item['content'] ?? null) : null;
                    if (is_array($content) && in_array('refusal', array_column($content, 'type'), true)) {
                        return 'REFUSAL';
                    }
                }
            }

            return 'STOP';
        }

        $choices = $decoded['choices'] ?? null;
        $first = is_array($choices) ? ($choices[0] ?? null) : null;

        return match (is_array($first) ? ($first['finish_reason'] ?? null) : null) {
            'stop' => 'STOP',
            'length' => 'MAX_TOKENS',
            'content_filter' => 'SAFETY',
            default => null,
        };
    }

    /** @param array<string, string|list<string>> $headers */
    private function logDiagnostic(string $event, OperationPurpose $purpose, int $status, array $headers): void
    {
        if ($this->logger === null) {
            return;
        }

        $requestId = $headers['x-request-id'] ?? $headers['X-Request-Id'] ?? null;
        if (is_array($requestId)) {
            $requestId = $requestId[0] ?? null;
        }

        $this->logger->warning($event, [
            'purpose' => $purpose->value,
            'status' => $status,
            'request_id' => $requestId,
        ]);
    }

    /** @param array<string, string|list<string>> $headers */
    public function classifyHttpError(int $httpStatus, string $body, array $headers = [], ?int $nowTimestamp = null): ProviderErrorClassification
    {
        $retryAfter = ProviderErrorClassification::parseRetryAfterSeconds($headers, $nowTimestamp);
        $errorCode = null;
        $errorType = null;

        try {
            $decoded = json_decode($body, associative: true, flags: JSON_THROW_ON_ERROR);
            if (is_array($decoded) && is_array($decoded['error'] ?? null)) {
                $errorCode = is_string($decoded['error']['code'] ?? null) ? strtolower($decoded['error']['code']) : null;
                $errorType = is_string($decoded['error']['type'] ?? null) ? strtolower($decoded['error']['type']) : null;
            }
        } catch (JsonException) {
            // Non-JSON error bodies fall back to HTTP status classification.
        }

        $signal = $errorCode ?? $errorType;
        $parsedCode = ProviderErrorCode::tryFromSignal($errorCode);
        $parsedType = ProviderErrorCode::tryFromSignal($errorType);

        if ($httpStatus === 429) {
            if ($this->isSpendLimitSignal($errorCode, $parsedCode)) {
                return new ProviderErrorClassification(
                    kind: ProviderErrorKind::SpendLimitExceeded,
                    providerCode: $errorCode,
                    retryAfterSeconds: null,
                    pauseBillingGroup: false,
                    shouldFailFast: true,
                    errorCode: $parsedCode,
                );
            }
            if ($parsedCode?->isBalanceExhausted() === true) {
                return new ProviderErrorClassification(
                    kind: ProviderErrorKind::BalanceExhausted,
                    providerCode: $parsedCode->value,
                    retryAfterSeconds: null,
                    pauseBillingGroup: false,
                    shouldFailFast: true,
                    errorCode: $parsedCode,
                );
            }
            if ($this->isSpendLimitSignal($errorType, $parsedType)) {
                return new ProviderErrorClassification(
                    kind: ProviderErrorKind::SpendLimitExceeded,
                    providerCode: $signal,
                    retryAfterSeconds: null,
                    pauseBillingGroup: false,
                    shouldFailFast: true,
                    errorCode: $parsedType,
                );
            }
            if ($parsedType?->isBalanceExhausted() === true) {
                return new ProviderErrorClassification(
                    kind: ProviderErrorKind::BalanceExhausted,
                    providerCode: $signal,
                    retryAfterSeconds: null,
                    pauseBillingGroup: false,
                    shouldFailFast: true,
                    errorCode: $parsedType,
                );
            }

            return new ProviderErrorClassification(
                kind: ProviderErrorKind::TransientRateLimit,
                providerCode: $signal ?? ProviderErrorCode::RateLimitExceeded->value,
                retryAfterSeconds: $retryAfter,
                pauseBillingGroup: false,
                shouldFailFast: false,
                errorCode: $parsedCode ?? $parsedType ?? ProviderErrorCode::RateLimitExceeded,
            );
        }

        if ($httpStatus === 402) {
            $resolved = $parsedCode ?? $parsedType ?? ProviderErrorCode::PaymentRequired;

            return new ProviderErrorClassification(
                kind: ProviderErrorKind::BalanceExhausted,
                providerCode: $signal ?? $resolved->value,
                retryAfterSeconds: null,
                pauseBillingGroup: false,
                shouldFailFast: true,
                errorCode: $resolved,
            );
        }

        if (in_array($httpStatus, [401, 403], true)) {
            $resolved = $parsedCode ?? $parsedType ?? ProviderErrorCode::AuthExpired;

            return new ProviderErrorClassification(
                kind: ProviderErrorKind::AuthExpired,
                providerCode: $signal,
                retryAfterSeconds: null,
                pauseBillingGroup: false,
                shouldFailFast: true,
                errorCode: $resolved,
            );
        }

        if ($httpStatus === 408) {
            return new ProviderErrorClassification(
                kind: ProviderErrorKind::Timeout,
                providerCode: $signal ?? ProviderErrorCode::Timeout->value,
                retryAfterSeconds: $retryAfter,
                pauseBillingGroup: false,
                shouldFailFast: false,
                errorCode: ProviderErrorCode::Timeout,
            );
        }

        if ($httpStatus === 400 && ($parsedCode === ProviderErrorCode::ContextLengthExceeded || $parsedType === ProviderErrorCode::ContextLengthExceeded)) {
            return new ProviderErrorClassification(
                kind: ProviderErrorKind::ContextLengthExceeded,
                providerCode: ProviderErrorCode::ContextLengthExceeded->value,
                retryAfterSeconds: null,
                pauseBillingGroup: false,
                shouldFailFast: true,
                errorCode: ProviderErrorCode::ContextLengthExceeded,
            );
        }

        if ($httpStatus === 503) {
            return new ProviderErrorClassification(
                kind: ProviderErrorKind::ServiceUnavailable,
                providerCode: $signal ?? ProviderErrorCode::ServiceUnavailable->value,
                retryAfterSeconds: $retryAfter,
                pauseBillingGroup: false,
                shouldFailFast: false,
                errorCode: ProviderErrorCode::ServiceUnavailable,
            );
        }

        if (in_array($httpStatus, [400, 404, 422], true)) {
            return new ProviderErrorClassification(
                kind: ProviderErrorKind::ClientRejected,
                providerCode: $signal,
                retryAfterSeconds: null,
                pauseBillingGroup: false,
                shouldFailFast: true,
                errorCode: $parsedCode ?? $parsedType,
            );
        }

        return new ProviderErrorClassification(
            kind: ProviderErrorKind::Unknown,
            providerCode: $signal,
            retryAfterSeconds: null,
            pauseBillingGroup: false,
            shouldFailFast: false,
            errorCode: $parsedCode ?? $parsedType,
        );
    }

    /** @param array<string, string|list<string>> $headers */
    private static function normalizedContentType(array $headers): ?string
    {
        foreach ($headers as $name => $value) {
            if (strtolower($name) !== 'content-type') {
                continue;
            }
            $raw = is_array($value) ? ($value[0] ?? null) : $value;
            if (! is_string($raw) || trim($raw) === '') {
                return null;
            }
            $semicolon = strpos($raw, ';');
            $mediaType = $semicolon === false ? $raw : substr($raw, 0, $semicolon);

            return strtolower(trim($mediaType));
        }

        return null;
    }

    private static function isDownloadContentType(?string $contentType): bool
    {
        return in_array($contentType, [
            'application/jsonl',
            'application/x-ndjson',
            'application/ndjson',
            'application/octet-stream',
            'text/plain',
            'text/jsonl',
            'text/x-ndjson',
        ], true);
    }

    private static function isValidJsonlBody(string $body, ?string $contentType): bool
    {
        if ($contentType === 'application/json') {
            return false;
        }

        $trimmed = rtrim($body, "\r\n");
        if (trim($trimmed) === '') {
            return false;
        }

        $validLines = 0;
        foreach (explode("\n", $trimmed) as $line) {
            if (trim($line) === '') {
                continue;
            }
            try {
                $parsed = json_decode($line, associative: true, depth: 64, flags: JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                return false;
            }
            if (! is_array($parsed) || $parsed === [] || array_is_list($parsed)) {
                return false;
            }
            $validLines++;
        }

        return $validLines > 0;
    }

    private function isSpendLimitSignal(?string $signal, ?ProviderErrorCode $parsed): bool
    {
        if ($parsed?->isSpendLimit() === true) {
            return true;
        }

        return $signal !== null && str_ends_with($signal, '_spend_limit_exceeded');
    }
}
