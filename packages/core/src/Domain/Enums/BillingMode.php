<?php

declare(strict_types=1);

namespace ControLlm\Domain\Enums;

use Packman\Attributes\Api;

/**
 * Metering billing mode governing whether a call accrues provider COGS and requires quota reservation.
 */
#[Api(since: '1.3')]
enum BillingMode: string
{
    case MeteredApi = 'metered_api';
    case SubscriptionQuota = 'subscription_quota';
    case Byok = 'byok';

    public function requiresQuotaReservation(): bool
    {
        return $this !== self::Byok;
    }
}
