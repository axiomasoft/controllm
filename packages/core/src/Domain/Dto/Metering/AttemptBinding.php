<?php

declare(strict_types=1);

namespace ControLlm\Domain\Dto\Metering;

use InvalidArgumentException;
use Packman\Attributes\Api;

/**
 * Immutable cryptographic binding linking a provider receipt to its physical attempt and reservation.
 */
#[Api(since: '1.3')]
final readonly class AttemptBinding
{
    private const string UUID_PATTERN = '/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/iD';

    public function __construct(
        public string $physicalCallId,
        public string $logicalRequestId,
        public int $requestEpoch = 1,
        public ?string $reservationId = null,
        public ?int $dispatchFence = null,
    ) {
        if (preg_match(self::UUID_PATTERN, $physicalCallId) !== 1
            || preg_match(self::UUID_PATTERN, $logicalRequestId) !== 1
            || $requestEpoch < 1
            || ($dispatchFence !== null && $dispatchFence < 1)
            || ($reservationId !== null && ! ModelSpec::validIdentifier($reservationId, 128))) {
            throw new InvalidArgumentException('Invalid provider attempt binding.');
        }
    }

    /** @return array{physical_call_id: string, logical_request_id: string, request_epoch: int, reservation_id: ?string, dispatch_fence: ?int} */
    public function toArray(): array
    {
        return [
            'physical_call_id' => $this->physicalCallId,
            'logical_request_id' => $this->logicalRequestId,
            'request_epoch' => $this->requestEpoch,
            'reservation_id' => $this->reservationId,
            'dispatch_fence' => $this->dispatchFence,
        ];
    }

    /** @param array<array-key, mixed> $fields */
    public static function fromArray(array $fields): self
    {
        if (count($fields) !== 5
            || ! is_string($fields['physical_call_id'] ?? null)
            || ! is_string($fields['logical_request_id'] ?? null)
            || ! is_int($fields['request_epoch'] ?? null)
            || ! array_key_exists('reservation_id', $fields)
            || ! array_key_exists('dispatch_fence', $fields)
            || ($fields['reservation_id'] !== null && ! is_string($fields['reservation_id']))
            || ($fields['dispatch_fence'] !== null && ! is_int($fields['dispatch_fence']))) {
            throw new InvalidArgumentException('Invalid provider attempt binding object.');
        }

        return new self(
            physicalCallId: $fields['physical_call_id'],
            logicalRequestId: $fields['logical_request_id'],
            requestEpoch: $fields['request_epoch'],
            reservationId: $fields['reservation_id'],
            dispatchFence: $fields['dispatch_fence'],
        );
    }
}
