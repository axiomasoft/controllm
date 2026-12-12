<?php

declare(strict_types=1);

namespace ControLlm\Application\Providers;

use ControLlm\Application\Execution\ProviderOperationPlan;
use ControLlm\Application\Execution\ProviderWireRequest;
use ControLlm\Configuration\WireOptions;
use ControLlm\Domain\Dto\Cache\FileAssetKey;
use ControLlm\Domain\Dto\Cache\ProviderCapabilities;
use ControLlm\Domain\Dto\Cache\ProviderFileAsset;
use ControLlm\Domain\Enums\AuthHeaderScheme;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Errors\OperationDenied;
use Packman\Attributes\Api;

/**
 * Pure REST codec for OpenAI Files API (`POST /v1/files`, `DELETE /v1/files/{id}`).
 */
#[Api(since: '1.0')]
final readonly class OpenAiFileClient
{
    public function __construct(
        private string $origin = 'https://api.openai.com',
        private WireOptions $wireOptions = new WireOptions,
    ) {}

    public function upload(
        ProviderOperationPlan $plan,
        ProviderCapabilities $capabilities,
        FileAssetKey $key,
        string $bytes,
        string $filePurpose = 'user_data',
    ): ProviderWireRequest {
        if ($plan->identity->purpose !== OperationPurpose::FileUpload) {
            throw new OperationDenied('invalid_openai_file_upload_purpose');
        }
        $key->assertContext($plan->context);
        if (! $capabilities->files || $bytes === '' || strlen($bytes) > $capabilities->maximumFileBytes
            || hash('sha256', $bytes) !== $key->contentHash
            || ! in_array($plan->identity->inputHash, [$key->hash, $key->replacementInputHash()], true)) {
            throw new OperationDenied('immutable_file_or_capability_mismatch');
        }

        $boundary = $this->wireOptions->boundaryPrefix.hash('sha256', $bytes.$key->mime);
        if (str_contains($bytes, $boundary)) {
            throw new OperationDenied('multipart_boundary_conflict');
        }

        $extension = match ($key->mime) {
            'application/pdf' => 'pdf',
            'image/png' => 'png',
            'image/jpeg' => 'jpg',
            'text/plain' => 'txt',
            default => 'bin',
        };
        $filename = $key->contentHash.'.'.$extension;

        $body = '--'.$boundary."\r\n"
            ."Content-Disposition: form-data; name=\"purpose\"\r\n\r\n"
            .$filePurpose."\r\n"
            .'--'.$boundary."\r\n"
            .'Content-Disposition: form-data; name="file"; filename="'.$filename."\"\r\n"
            .'Content-Type: '.$key->mime."\r\n\r\n"
            .$bytes."\r\n"
            .'--'.$boundary."--\r\n";

        $resolvedOrigin = rtrim($this->origin, '/');

        return new ProviderWireRequest(
            operation: $plan,
            method: 'POST',
            endpoint: $resolvedOrigin.'/v1/files',
            allowedOrigin: $resolvedOrigin,
            body: $body,
            contentType: 'multipart/form-data; boundary='.$boundary,
            headers: [],
            assetKey: $key,
            capabilities: $capabilities,
            authScheme: AuthHeaderScheme::Bearer,
            wireOptions: $this->wireOptions,
        );
    }

    public function lookupFile(
        ProviderOperationPlan $plan,
        FileAssetKey $key,
        string $fileId,
        ProviderCapabilities $capabilities,
    ): ProviderWireRequest {
        $this->assertAssetOperation($plan, $key, $capabilities, OperationPurpose::Lookup);
        if ($plan->identity->inputHash !== $key->hash || preg_match('/^file-[a-zA-Z0-9_-]+$/D', $fileId) !== 1) {
            throw new OperationDenied('asset_lookup_identity_drift');
        }

        return $this->fileRequest($plan, 'GET', $fileId, $key, $capabilities);
    }

    public function deleteFile(
        ProviderOperationPlan $plan,
        FileAssetKey $key,
        ProviderFileAsset $asset,
        ProviderCapabilities $capabilities,
    ): ProviderWireRequest {
        $this->assertAssetOperation($plan, $key, $capabilities, OperationPurpose::Delete);
        $asset->key->assertContext($plan->context);
        if ($plan->identity->inputHash !== $key->hash || $asset->key->hash !== $key->hash
            || preg_match('~^openai://files/(file-[a-zA-Z0-9_-]+)$~D', $asset->uri, $matches) !== 1) {
            throw new OperationDenied('asset_delete_identity_drift');
        }

        return $this->fileRequest($plan, 'DELETE', $matches[1], $key, $capabilities);
    }

    private function assertAssetOperation(
        ProviderOperationPlan $plan,
        FileAssetKey $key,
        ProviderCapabilities $capabilities,
        OperationPurpose $purpose,
    ): void {
        if ($plan->identity->purpose !== $purpose || ! $capabilities->files) {
            throw new OperationDenied('asset_operation_configuration_hold');
        }
        $capabilities->assertContext($plan->context, 'responses');
        $key->assertContext($plan->context);
    }

    public function delete(ProviderOperationPlan $plan, string $fileId): ProviderWireRequest
    {
        if ($plan->identity->purpose !== OperationPurpose::Delete || $fileId === '' || preg_match('/^[a-zA-Z0-9_-]+$/D', $fileId) !== 1) {
            throw new OperationDenied('invalid_openai_file_delete');
        }

        return $this->fileRequest($plan, 'DELETE', $fileId);
    }

    private function fileRequest(
        ProviderOperationPlan $plan,
        string $method,
        string $fileId,
        ?FileAssetKey $key = null,
        ?ProviderCapabilities $capabilities = null,
    ): ProviderWireRequest {
        $resolvedOrigin = rtrim($this->origin, '/');

        return new ProviderWireRequest(
            operation: $plan,
            method: $method,
            endpoint: $resolvedOrigin.'/v1/files/'.$fileId,
            allowedOrigin: $resolvedOrigin,
            body: '',
            contentType: 'application/json',
            headers: [],
            assetKey: $key,
            capabilities: $capabilities,
            authScheme: AuthHeaderScheme::Bearer,
            wireOptions: $this->wireOptions,
        );
    }
}
