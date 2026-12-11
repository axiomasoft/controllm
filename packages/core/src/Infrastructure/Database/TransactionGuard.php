<?php

declare(strict_types=1);

namespace ControLlm\Infrastructure\Database;

use DomainException;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use LogicException;
use Packman\Attributes\Internal;

/**
 * Guards database transaction boundaries: requires an active transaction for ledger mutations
 * and forbids active transactions around external network or object-storage I/O.
 *
 * @internal
 */
#[Internal]
final readonly class TransactionGuard
{
    public static function requireActive(string $operation, ?ConnectionInterface $connection = null): void
    {
        $db = $connection ?? DB::connection();
        if ($db->transactionLevel() === 0) {
            throw new LogicException($operation.' must run inside the caller ledger transaction.');
        }
    }

    public static function forbidActive(string $operation, ?ConnectionInterface $connection = null, ?string $message = null): void
    {
        $db = $connection ?? DB::connection();
        if ($db->transactionLevel() !== 0) {
            throw new DomainException($message ?? ($operation.' must run outside database transactions.'));
        }
    }
}
