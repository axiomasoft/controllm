<?php

declare(strict_types=1);

namespace ControLlm\Domain\Enums;

use Packman\Attributes\Api;

/**
 * 15-state metering lifecycle FSM enforcing durable intent-before-dispatch and terminal immutability.
 */
#[Api(since: '1.3')]
enum MeteringState: string
{
    case Initialized = 'initialized';
    case Clamped = 'clamped';
    case PreAuthorized = 'pre_authorized';
    case IntentPrepared = 'intent_prepared';
    case Dispatched = 'dispatched';
    case DispatchedNoReceipt = 'dispatched_no_receipt';
    case ReceiptPendingVerification = 'receipt_pending_verification';
    case ReceiptVerified = 'receipt_verified';
    case SettlementDispatched = 'settlement_dispatched';
    case SettlementUnknown = 'settlement_unknown';
    case SettledExact = 'settled_exact';
    case SettledUnderReserved = 'settled_under_reserved';
    case SettlementDrift = 'settlement_drift';
    case AbortedBeforeDispatch = 'aborted_before_dispatch';
    case QuarantinedForManualRecovery = 'quarantined_for_manual_recovery';

    public function isTerminal(): bool
    {
        return match ($this) {
            self::SettledExact,
            self::SettledUnderReserved,
            self::SettlementDrift,
            self::AbortedBeforeDispatch,
            self::QuarantinedForManualRecovery => true,
            default => false,
        };
    }

    /** @return list<self> */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Initialized => [self::Clamped, self::PreAuthorized, self::AbortedBeforeDispatch],
            self::Clamped => [self::PreAuthorized, self::AbortedBeforeDispatch],
            self::PreAuthorized => [self::IntentPrepared, self::Dispatched, self::AbortedBeforeDispatch],
            self::IntentPrepared => [self::Dispatched, self::AbortedBeforeDispatch],
            self::Dispatched => [self::ReceiptPendingVerification, self::DispatchedNoReceipt],
            self::DispatchedNoReceipt => [self::ReceiptPendingVerification, self::QuarantinedForManualRecovery],
            self::ReceiptPendingVerification => [self::ReceiptVerified, self::QuarantinedForManualRecovery],
            self::ReceiptVerified => [self::SettlementDispatched],
            self::SettlementDispatched => [
                self::SettledExact,
                self::SettledUnderReserved,
                self::SettlementDrift,
                self::SettlementUnknown,
                self::QuarantinedForManualRecovery,
            ],
            self::SettlementUnknown => [
                self::SettledExact,
                self::SettledUnderReserved,
                self::SettlementDrift,
                self::QuarantinedForManualRecovery,
            ],
            self::SettledExact,
            self::SettledUnderReserved,
            self::SettlementDrift,
            self::AbortedBeforeDispatch,
            self::QuarantinedForManualRecovery => [],
        };
    }

    public function canTransitionTo(self $next): bool
    {
        return in_array($next, $this->allowedTransitions(), true);
    }
}
