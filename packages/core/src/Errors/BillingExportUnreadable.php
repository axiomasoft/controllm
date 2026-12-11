<?php

declare(strict_types=1);

namespace ControLlm\Errors;

use Override;
use Packman\Attributes\Api;
use Packman\Errors\Data\ErrorDescriptor;
use Packman\Errors\Enums\ErrorCategory;
use Packman\Errors\Exceptions\CodedException;

/**
 * Thrown when a provider billing export CSV is unreadable, empty, has unexpected headers, or uses non-USD currency.
 */
#[Api(since: '1.0')]
final class BillingExportUnreadable extends CodedException
{
    #[Override]
    public function errorDescriptor(): ErrorDescriptor
    {
        return new ErrorDescriptor(
            code: ControLlmErrorCode::BillingExportUnreadable,
            category: ErrorCategory::Validation,
        );
    }
}
