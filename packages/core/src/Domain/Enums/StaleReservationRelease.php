<?php

declare(strict_types=1);

namespace ControLlm\Domain\Enums;

use Packman\Attributes\Api;

/**
 * Outcome of releasing a stale `unknown` reservation after re-checking under locks.
 */
#[Api(since: '1.0')]
enum StaleReservationRelease: string
{
    case Released = 'released';
    case RequestResolved = 'request_resolved';
    case ReservationClosed = 'reservation_closed';
}
