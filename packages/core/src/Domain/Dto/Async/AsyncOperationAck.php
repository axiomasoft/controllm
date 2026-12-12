<?php

declare(strict_types=1);

namespace ControLlm\Domain\Dto\Async;

use ControLlm\Domain\Enums\AsyncOperationStatus;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Packman\Attributes\Api;

#[Api(since: '1.1')]
final readonly class AsyncOperationAck
{
    public function __construct(public string $jobId, public AsyncOperationStatus $status)
    {
        if (! Str::isUuid($jobId) || ! $status->isReportedByHub()) {
            throw new InvalidArgumentException('Invalid async operation metadata.');
        }
    }

    /** @param array<string,mixed> $metadata */
    public static function fromMetadata(array $metadata): self
    {
        $status = AsyncOperationStatus::fromHub($metadata['status'] ?? null)
            ?? throw new InvalidArgumentException('Invalid async operation metadata.');

        return new self(is_string($metadata['job_id'] ?? null) ? $metadata['job_id'] : '', $status);
    }
}
