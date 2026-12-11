<?php

declare(strict_types=1);

namespace ControLlm\Application\Providers;

use ControLlm\Application\Execution\AssetRecoveryPolicy;
use ControLlm\Contracts\Execution\HeaderAwareReceiptPolicy;
use ControLlm\Domain\Dto\Cache\ContextCacheKey;
use ControLlm\Domain\Dto\Cache\FileAssetKey;
use ControLlm\Domain\Dto\Cache\ProviderFileAsset;
use ControLlm\Domain\Dto\Requests\ProviderUsage;
use ControLlm\Domain\Dto\Requests\ReceiptAssessment;
use ControLlm\Domain\Dto\Requests\VerifiedReceipt;
use ControLlm\Domain\Enums\OperationPurpose;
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
final readonly class OpenAiReceiptPolicy implements AssetRecoveryPolicy, HeaderAwareReceiptPolicy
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
        $decoded = null;
        if ($body !== '') {
            try {
                $parsed = json_decode($body, associative: true, depth: 64, flags: JSON_THROW_ON_ERROR);
                if (is_array($parsed)) {
                    $decoded = $parsed;
                }
            } catch (JsonException) {
                if ($status >= 200 && $status < 300) {
                    $this->logDiagnostic('openai_malformed_json_2xx', $purpose, $status, $headers);

                    return new ReceiptAssessment(ReceiptOutcome::Unknown, null, 'openai/1:malformed_json_body');
                }
            }
        }

        if ($status >= 200 && $status < 300) {
            if ($purpose === OperationPurpose::Delete) {
                $deleted = is_array($decoded) && (($decoded['deleted'] ?? true) === true);

                return $deleted
                    ? new ReceiptAssessment(ReceiptOutcome::Success, '0', 'openai/1:file_deleted')
                    : new ReceiptAssessment(ReceiptOutcome::Unknown, null, 'openai/1:file_delete_unconfirmed');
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

            $model = is_string($decoded['model'] ?? null) && preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._\/:+-]{0,127}$/D', $decoded['model']) === 1
                ? $decoded['model']
                : null;

            /** @var array<string, mixed> $decodedMap */
            $decodedMap = $decoded;

            return new ReceiptAssessment(
                outcome: ReceiptOutcome::Success,
                cost: null,
                policyEvidence: 'openai/1:http_2xx',
                usage: $this->extractUsage($decodedMap),
                resolvedModelVersion: $model,
            );
        }

        if ($status === 408 || $status === 409 || $status === 429 || $status >= 500) {
            $this->logDiagnostic('openai_transient_or_ambiguous_status', $purpose, $status, $headers);

            return new ReceiptAssessment(
                outcome: $status === 429 ? ReceiptOutcome::NonbillableRetry : ReceiptOutcome::Unknown,
                cost: $status === 429 ? '0' : null,
                policyEvidence: 'openai/1:http_'.$status,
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
        $state = match ($rawStatus) {
            'uploaded', 'pending', 'processing' => 'PROCESSING',
            'error', 'failed' => 'FAILED',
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
        $output = $usage['output_tokens'] ?? $usage['completion_tokens'] ?? 0;
        if (! is_int($input) || ! is_int($output) || $input < 0 || $output < 0) {
            return null;
        }

        $cached = 0;
        if (is_array($usage['input_tokens_details'] ?? null) && is_int($usage['input_tokens_details']['cached_tokens'] ?? null)) {
            $cached = $usage['input_tokens_details']['cached_tokens'];
        } elseif (is_array($usage['prompt_tokens_details'] ?? null) && is_int($usage['prompt_tokens_details']['cached_tokens'] ?? null)) {
            $cached = $usage['prompt_tokens_details']['cached_tokens'];
        }

        $thoughts = 0;
        if (is_array($usage['output_tokens_details'] ?? null) && is_int($usage['output_tokens_details']['reasoning_tokens'] ?? null)) {
            $thoughts = $usage['output_tokens_details']['reasoning_tokens'];
        } elseif (is_array($usage['completion_tokens_details'] ?? null) && is_int($usage['completion_tokens_details']['reasoning_tokens'] ?? null)) {
            $thoughts = $usage['completion_tokens_details']['reasoning_tokens'];
        }

        $safeCached = max(0, min($cached, $input));

        return new ProviderUsage(
            uncachedInput: max(0, $input - $safeCached),
            cachedInput: $safeCached,
            output: $output,
            thinking: max(0, $thoughts),
            cacheStorageTokenHours: 0,
            unknown: false,
        );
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
}
