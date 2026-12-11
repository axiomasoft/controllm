<?php

declare(strict_types=1);

namespace ControLlm\Application\Providers;

use ControLlm\Application\Execution\ProviderOperationPlan;
use ControLlm\Application\Execution\ProviderWireRequest;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Configuration\WireOptions;
use ControLlm\Domain\Dto\Cache\CachePrefix;
use ControLlm\Domain\Dto\Cache\ContextCacheAsset;
use ControLlm\Domain\Dto\Cache\ContextCacheKey;
use ControLlm\Domain\Dto\Cache\FileAssetKey;
use ControLlm\Domain\Dto\Cache\ProviderCapabilities;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Errors\OperationDenied;
use ControLlm\Infrastructure\Eloquent\LlmModel;
use Packman\Attributes\Api;

/**
 * Pure REST codec for Gemini Files API and legacy Gemini 2.5/3 Explicit Context Cache.
 */
#[Api(since: '1.0')]
final readonly class GeminiAssetClient
{
    public function __construct(
        private string $origin = 'https://generativelanguage.googleapis.com',
        private WireOptions $wireOptions = new WireOptions,
    ) {}

    public function upload(ProviderOperationPlan $plan, ProviderCapabilities $capabilities, FileAssetKey $key, string $bytes): ProviderWireRequest
    {
        $this->assertPlan($plan, $capabilities, OperationPurpose::FileUpload);
        $key->assertContext($plan->context);
        if (! $capabilities->files || $bytes === '' || strlen($bytes) > $capabilities->maximumFileBytes || hash('sha256', $bytes) !== $key->contentHash
            || ! in_array($plan->identity->inputHash, [$key->hash, $key->replacementInputHash()], true)) {
            throw new OperationDenied('immutable_file_or_capability_mismatch');
        }
        $boundary = $this->wireOptions->boundaryPrefix.hash('sha256', $bytes.$key->mime);
        if (str_contains($bytes, $boundary)) {
            throw new OperationDenied('multipart_boundary_conflict');
        }
        $body = '--'.$boundary."\r\nContent-Type: application/json; charset=UTF-8\r\n\r\n"
            .CanonicalJson::encode(['file' => ['displayName' => $key->contentHash]])
            ."\r\n--".$boundary."\r\nContent-Type: ".$key->mime."\r\n\r\n".$bytes."\r\n--".$boundary."--\r\n";

        $resolvedOrigin = rtrim($this->origin, '/');

        return new ProviderWireRequest(
            operation: $plan,
            method: 'POST',
            endpoint: $resolvedOrigin.'/upload/'.$plan->context->apiVersion.'/files',
            allowedOrigin: $resolvedOrigin,
            body: $body,
            contentType: 'multipart/related; boundary='.$boundary,
            headers: ['X-Goog-Upload-Protocol' => 'multipart'],
            assetKey: $key,
            capabilities: $capabilities,
            wireOptions: $this->wireOptions,
        );
    }

    public function createCache(
        ProviderOperationPlan $plan,
        ProviderCapabilities $capabilities,
        CachePrefix $prefix,
        int $tokens,
        ?int $expectedReuses,
        int $savedMicrosPerReuse,
        int $ttlSeconds,
    ): ?ProviderWireRequest {
        $this->assertPlan($plan, $capabilities, OperationPurpose::CacheCreate);
        if ($prefix->key->context->json !== $plan->context->json || $tokens < 0 || $savedMicrosPerReuse < 0) {
            throw new OperationDenied('cache_identity_drift');
        }
        if (! $capabilities->explicitCache
            || GeminiGenerateContentClient::isGemini4($plan->context->model)
            || $tokens < $capabilities->minimumCacheTokens
            || $expectedReuses === null
            || $expectedReuses < 1) {
            return null;
        }
        $this->assertTtl($plan, $capabilities, $tokens, $ttlSeconds);
        if (bccomp(bcmul((string) $expectedReuses, (string) $savedMicrosPerReuse), bcmul($plan->pricing->upperBound, '1000000', 0)) <= 0) {
            return null;
        }
        foreach ($prefix->files as $file) {
            if (! $file->usable() || strtotime($file->expiresAt) < time() + $ttlSeconds) {
                throw new OperationDenied('file_asset_unavailable');
            }
        }

        $resolvedOrigin = rtrim($this->origin, '/');

        return new ProviderWireRequest(
            operation: $plan,
            method: 'POST',
            endpoint: $resolvedOrigin.'/'.$plan->context->apiVersion.'/cachedContents',
            allowedOrigin: $resolvedOrigin,
            body: CanonicalJson::encode([
                'model' => 'models/'.$plan->context->model,
                'ttl' => $ttlSeconds.'s',
                'systemInstruction' => ['parts' => [['text' => $prefix->system->content]]],
                'contents' => [['role' => 'user', 'parts' => GeminiGenerateContentClient::fileParts($prefix)]],
            ]),
            assetKey: $prefix->key,
            capabilities: $capabilities,
            wireOptions: $this->wireOptions,
        );
    }

    public function refreshCache(
        ProviderOperationPlan $plan,
        ProviderCapabilities $capabilities,
        ContextCacheAsset $cache,
        int $tokens,
        int $ttlSeconds,
    ): ProviderWireRequest {
        $this->assertPlan($plan, $capabilities, OperationPurpose::CacheRefresh);
        if (! $capabilities->explicitCache
            || GeminiGenerateContentClient::isGemini4($plan->context->model)
            || $cache->key->context->json !== $plan->context->json
            || preg_match('~^cachedContents/[a-zA-Z0-9_-]+$~D', $cache->name) !== 1) {
            throw new OperationDenied('cache_identity_drift');
        }
        $this->assertTtl($plan, $capabilities, $tokens, $ttlSeconds);

        $resolvedOrigin = rtrim($this->origin, '/');

        return new ProviderWireRequest(
            operation: $plan,
            method: 'PATCH',
            endpoint: $resolvedOrigin.'/'.$plan->context->apiVersion.'/'.$cache->name.'?updateMask=ttl',
            allowedOrigin: $resolvedOrigin,
            body: CanonicalJson::encode(['ttl' => $ttlSeconds.'s']),
            assetKey: $cache->key,
            capabilities: $capabilities,
            wireOptions: $this->wireOptions,
        );
    }

    public function lookup(
        ProviderOperationPlan $plan,
        ProviderCapabilities $capabilities,
        FileAssetKey|ContextCacheKey $key,
        string $resource,
    ): ProviderWireRequest {
        $this->assertPlan($plan, $capabilities, OperationPurpose::Lookup);
        $isCachedContent = str_starts_with($resource, 'cachedContents/');
        if (preg_match('~^(files/[a-z0-9-]+|cachedContents/[a-zA-Z0-9_-]+)$~D', $resource) !== 1
            || str_starts_with($resource, 'files/') && ! $capabilities->files
            || $isCachedContent && (! $capabilities->explicitCache || GeminiGenerateContentClient::isGemini4($plan->context->model))) {
            throw new OperationDenied('asset_lookup_unsupported');
        }

        if ($key instanceof FileAssetKey) {
            $key->assertContext($plan->context);
        }
        if ($plan->identity->inputHash !== $key->hash || ($key instanceof ContextCacheKey && $key->context->json !== $plan->context->json)) {
            throw new OperationDenied('asset_lookup_identity_drift');
        }

        $resolvedOrigin = rtrim($this->origin, '/');

        return new ProviderWireRequest(
            operation: $plan,
            method: 'GET',
            endpoint: $resolvedOrigin.'/'.$plan->context->apiVersion.'/'.$resource,
            allowedOrigin: $resolvedOrigin,
            body: '',
            assetKey: $key,
            capabilities: $capabilities,
            wireOptions: $this->wireOptions,
        );
    }

    private function assertPlan(ProviderOperationPlan $plan, ProviderCapabilities $capabilities, OperationPurpose $purpose): void
    {
        LlmModel::assertAllowedModelKey($plan->context->model);
        if (GeminiGenerateContentClient::isGemini4($plan->context->model) && $plan->context->apiVersion !== 'v1') {
            throw new OperationDenied('gemini4_requires_ga_v1');
        }
        $capabilities->assertContext($plan->context, 'generateContent');
        if ($plan->identity->purpose !== $purpose || $plan->generation !== null || strtotime($plan->pricing->validUntil) <= time()) {
            throw new OperationDenied('asset_operation_configuration_hold');
        }
    }

    private function assertTtl(ProviderOperationPlan $plan, ProviderCapabilities $capabilities, int $tokens, int $ttl): void
    {
        $hours = bcdiv(bcadd(bcmul((string) $tokens, (string) $ttl), '3599'), '3600', 0);
        if ($tokens < 1 || $ttl < 1 || $ttl > $capabilities->maximumTtlSeconds
            || bccomp((string) $plan->pricing->storageTokenHoursMax, $hours) < 0) {
            throw new OperationDenied('cache_ttl_not_reserved');
        }
    }
}
