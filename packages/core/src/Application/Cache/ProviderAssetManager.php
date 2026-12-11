<?php

declare(strict_types=1);

namespace ControLlm\Application\Cache;

use ControLlm\Application\Execution\ProviderWireRequest;
use ControLlm\Application\Execution\ReceiptPolicies;
use ControLlm\Configuration\ControLlmOptions;
use ControLlm\Domain\Dto\Cache\ContextCacheAsset;
use ControLlm\Domain\Dto\Cache\ContextCacheKey;
use ControLlm\Domain\Dto\Cache\FileAssetKey;
use ControLlm\Domain\Dto\Cache\ProviderFileAsset;
use ControLlm\Domain\Dto\Requests\VerifiedReceipt;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Domain\Enums\ReceiptOutcome;
use ControLlm\Errors\OperationDenied;
use ControLlm\Infrastructure\Database\TransactionGuard;
use ControLlm\Infrastructure\Repositories\Cache\AssetRepository;
use ControLlm\Infrastructure\Repositories\Request\RequestRepository;
use Illuminate\Support\Facades\DB;
use Packman\Attributes\Api;

/**
 * Coordinates provider file/context-cache claim, restore, and expiration under ledger transactions.
 */
#[Api(since: '1.0')]
final readonly class ProviderAssetManager
{
    public function __construct(
        private AssetRepository $assets,
        private RequestRepository $requests,
        private ReceiptPolicies $policies,
        private ControLlmOptions $options = new ControLlmOptions,
    ) {}

    public function claim(FileAssetKey|ContextCacheKey $key, string $physicalCallId, ProviderWireRequest $wire): void
    {
        DB::connection($this->options->connection)->transaction(function () use ($key, $physicalCallId, $wire): void {
            $call = $this->requests->get($physicalCallId);
            if ($call->wireFingerprint !== $wire->fingerprint || $call->context->json !== $wire->operation->context->json || $wire->assetKey === null || $wire->assetKey->hash !== $key->hash) {
                throw new OperationDenied('sealed_wire_conflict');
            }
            $this->assets->claim($key, $call);
        });
    }

    public function restore(FileAssetKey|ContextCacheKey $key, VerifiedReceipt $receipt): ProviderFileAsset|ContextCacheAsset
    {
        if ($receipt->assessment->outcome !== ReceiptOutcome::Success || $receipt->status !== 200
            || ! in_array($receipt->call->purpose, [OperationPurpose::FileUpload, OperationPurpose::CacheCreate, OperationPurpose::CacheRefresh, OperationPurpose::Lookup, OperationPurpose::Delete], true)) {
            throw new OperationDenied('successful_asset_receipt_required');
        }
        $asset = $this->policies->assetMetadata($key, $receipt);
        DB::connection($this->options->connection)->transaction(fn () => $this->restoreLocked($asset, $receipt));

        return $asset;
    }

    /** Pure metadata preparation; the caller owns the later mutation. */
    public function prepareRecovery(VerifiedReceipt $receipt): ProviderFileAsset|ContextCacheAsset
    {
        if ($receipt->assessment->outcome !== ReceiptOutcome::Success || $receipt->status !== 200
            || ! in_array($receipt->call->purpose, [OperationPurpose::FileUpload, OperationPurpose::CacheCreate, OperationPurpose::CacheRefresh, OperationPurpose::Lookup, OperationPurpose::Delete], true)) {
            throw new OperationDenied('successful_asset_receipt_required');
        }
        $key = $this->assets->recoveryKey($receipt->call, $this->policies->assetResource($receipt));

        return $this->policies->assetMetadata($key, $receipt);
    }

    public function restoreLocked(ProviderFileAsset|ContextCacheAsset $asset, VerifiedReceipt $receipt): void
    {
        TransactionGuard::requireActive('ProviderAssetManager::restoreLocked', DB::connection($this->options->connection));
        $prepared = $this->prepareRecovery($receipt);
        $matches = match (true) {
            $prepared instanceof ProviderFileAsset && $asset instanceof ProviderFileAsset => $prepared->key->hash === $asset->key->hash
                && $prepared->uri === $asset->uri
                && $prepared->state === $asset->state
                && $prepared->expiresAt === $asset->expiresAt
                && $prepared->fileSizeBytes === $asset->fileSizeBytes,
            $prepared instanceof ContextCacheAsset && $asset instanceof ContextCacheAsset => $prepared->key->hash === $asset->key->hash
                && $prepared->name === $asset->name
                && $prepared->expiresAt === $asset->expiresAt,
            default => false,
        };
        if (! $matches) {
            throw new OperationDenied('asset_recovery_metadata_drift');
        }
        $call = $this->requests->lock($receipt->call);
        $this->requests->acceptReceiptLocked($receipt);
        $this->assets->restore($asset, $call);
    }

    public function invalidateMissing(FileAssetKey|ContextCacheKey $key, ProviderWireRequest $wire, VerifiedReceipt $receipt): void
    {
        if ($receipt->call->purpose !== OperationPurpose::Lookup || $receipt->status !== 404
            || $receipt->assessment->outcome !== ReceiptOutcome::NonbillableRetry
            || $wire->assetKey === null || $wire->assetKey->hash !== $key->hash
            || $receipt->call->wireFingerprint !== $wire->fingerprint) {
            throw new OperationDenied('known_nonbillable_asset_lookup_required');
        }
        DB::connection($this->options->connection)->transaction(function () use ($key, $receipt, $wire): void {
            $call = $this->requests->lock($receipt->call);
            $asset = $key instanceof FileAssetKey ? $this->assets->findFile($key) : $this->assets->findCache($key);
            $resource = $asset instanceof ProviderFileAsset ? basename($asset->uri) : ($asset?->name);
            $path = parse_url($wire->endpoint, PHP_URL_PATH);
            if (! is_string($resource) || ! is_string($path) || ! str_ends_with($path, '/'.$resource)) {
                throw new OperationDenied('asset_lookup_identity_drift');
            }
            $this->requests->acceptReceiptLocked($receipt);
            $this->assets->expire($key, $call);
        });
    }
}
