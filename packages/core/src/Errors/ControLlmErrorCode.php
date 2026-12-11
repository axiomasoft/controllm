<?php

declare(strict_types=1);

namespace ControLlm\Errors;

use Override;
use Packman\Attributes\Api;
use Packman\Errors\Contracts\ErrorCode;
use Packman\Errors\Enums\ErrorCategory;

/**
 * Stable wire error codes for ControLlm runtime, routing, billing, and schema failures.
 */
#[Api(since: '1.0')]
enum ControLlmErrorCode: string implements ErrorCode
{
    case OperationDenied = 'controllm.operation_denied';
    case DispatchWindowExpired = 'controllm.dispatch_window_expired';
    case ReceiptUnavailable = 'controllm.receipt_unavailable';
    case InvalidSchema = 'controllm.invalid_schema';
    case UnknownProviderDriver = 'controllm.unknown_provider_driver';
    case BillingExportUnreadable = 'controllm.billing_export_unreadable';
    case UnsupportedConsumer = 'controllm.unsupported_consumer';
    case RoutingAliasConflict = 'controllm.routing_alias_conflict';

    #[Override]
    public function value(): string
    {
        return $this->value;
    }

    public function category(): ErrorCategory
    {
        return match ($this) {
            self::OperationDenied => ErrorCategory::RateLimit,
            self::DispatchWindowExpired => ErrorCategory::Conflict,
            self::ReceiptUnavailable => ErrorCategory::NotFound,
            self::InvalidSchema,
            self::UnknownProviderDriver,
            self::BillingExportUnreadable,
            self::UnsupportedConsumer => ErrorCategory::Validation,
            self::RoutingAliasConflict => ErrorCategory::Internal,
        };
    }

    public function defaultStatus(): int
    {
        return match ($this) {
            self::OperationDenied => 429,
            self::DispatchWindowExpired => 409,
            self::ReceiptUnavailable => 404,
            self::InvalidSchema,
            self::UnknownProviderDriver,
            self::BillingExportUnreadable,
            self::UnsupportedConsumer => 422,
            self::RoutingAliasConflict => 500,
        };
    }

    public function title(): string
    {
        return match ($this) {
            self::OperationDenied => 'Provider operation denied',
            self::DispatchWindowExpired => 'Dispatch admission window expired',
            self::ReceiptUnavailable => 'Provider receipt unavailable',
            self::InvalidSchema => 'Invalid structured-output JSON schema',
            self::UnknownProviderDriver => 'Unknown LLM provider driver',
            self::BillingExportUnreadable => 'Billing export file unreadable',
            self::UnsupportedConsumer => 'Unsupported LLM consumer',
            self::RoutingAliasConflict => 'Conflicting purpose alias resolvers',
        };
    }

    public function isRetryable(): bool
    {
        return match ($this) {
            self::OperationDenied,
            self::DispatchWindowExpired => true,
            default => false,
        };
    }

    /** @return list<string> */
    public function detailKeys(): array
    {
        return match ($this) {
            self::UnknownProviderDriver => ['driver'],
            self::DispatchWindowExpired => ['evidence_code'],
            default => [],
        };
    }
}
