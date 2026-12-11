<?php

declare(strict_types=1);

namespace ControLlm\Infrastructure\Database;

use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use LogicException;
use Packman\Attributes\Internal;

/**
 * Reads authoritative database wall-clock time in UTC inside or outside transactions.
 *
 * @internal
 */
#[Internal]
final readonly class DatabaseClock
{
    public static function now(Connection $db): CarbonImmutable
    {
        $sql = $db->getDriverName() === 'pgsql'
            ? "SELECT to_char(clock_timestamp() AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US\"+00:00\"') AS db_now"
            : "SELECT strftime('%Y-%m-%dT%H:%M:%f+00:00', 'now') AS db_now";

        $row = $db->selectOne($sql);
        $raw = is_object($row) && is_string($row->db_now ?? null) ? $row->db_now : null;
        if ($raw === null) {
            throw new LogicException('Unable to read database clock.');
        }

        return CarbonImmutable::parse($raw, 'UTC')->utc();
    }
}
