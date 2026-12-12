<?php

declare(strict_types=1);

namespace ControLlm\Application\Execution;

use ControLlm\Contracts\Execution\AssetReceiptPolicy;
use ControLlm\Contracts\Execution\HeaderAwareReceiptPolicy;
use ControLlm\Contracts\Execution\ReceiptPolicy;
use ControLlm\Domain\Dto\Cache\ContextCacheAsset;
use ControLlm\Domain\Dto\Cache\ContextCacheKey;
use ControLlm\Domain\Dto\Cache\FileAssetKey;
use ControLlm\Domain\Dto\Cache\ProviderFileAsset;
use ControLlm\Domain\Dto\Requests\ReceiptAssessment;
use ControLlm\Domain\Dto\Requests\VerifiedReceipt;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Domain\Enums\ReceiptOutcome;
use ControLlm\Errors\OperationDenied;
use Illuminate\Container\Attributes\Singleton;
use Packman\Attributes\Api;

/**
 * Registry of provider response assessment policies; fails closed on unregistered providers.
 */
#[Api(since: '1.0')]
#[Singleton]
final class ReceiptPolicies
{
    /** @var array<string, ReceiptPolicy> */
    private array $policies = [];

    public function register(string $provider, ReceiptPolicy $policy): void
    {
        $this->policies[$provider] = $policy;
    }

    public function has(string $provider): bool
    {
        return isset($this->policies[$provider]);
    }

    public function for(string $provider): ?ReceiptPolicy
    {
        return $this->policies[$provider] ?? null;
    }

    /** @param array<string, string|list<string>> $headers */
    public function assess(string $provider, OperationPurpose $purpose, int $status, string $body, array $headers = []): ReceiptAssessment
    {
        if (! isset($this->policies[$provider])) {
            return new ReceiptAssessment(ReceiptOutcome::Unknown, null, 'unregistered_response_policy');
        }

        $policy = $this->policies[$provider];
        if ($policy instanceof HeaderAwareReceiptPolicy) {
            return $policy->assessWithHeaders($purpose, $status, $body, $headers);
        }

        return $policy->assess($purpose, $status, $body);
    }

    public function assetMetadata(FileAssetKey|ContextCacheKey $key, VerifiedReceipt $receipt): ProviderFileAsset|ContextCacheAsset
    {
        $policy = $this->policies[$receipt->call->context->provider] ?? null;
        if (! $policy instanceof AssetReceiptPolicy) {
            throw new OperationDenied('asset_metadata_policy_unregistered');
        }

        return $policy->assetMetadata($key, $receipt);
    }

    public function assetResource(VerifiedReceipt $receipt): string
    {
        $policy = $this->policies[$receipt->call->context->provider] ?? null;
        if (! $policy instanceof AssetRecoveryPolicy) {
            throw new OperationDenied('asset_recovery_policy_unregistered');
        }

        return $policy->assetResource($receipt);
    }
}
