<?php

declare(strict_types=1);

namespace ControLlm\Database;

use ControLlm\Laravel\TablePrefixResolver;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use InvalidArgumentException;
use Packman\Attributes\Internal;
use Packman\Config\Data\TablePrefix;

/**
 * Physical table registry for `axiomasoft/controllm-core`.
 *
 * @internal
 */
#[Internal]
final class PackageSchema
{
    /** @var list<string> */
    public const array TABLE_NOUNS = [
        'providers',
        'models',
        'accounts',
        'account_quota_snapshots',
        'prompts',
        'budget_accounts',
        'budget_periods',
        'provider_requests',
        'provider_calls',
        'budget_reservations',
        'financial_actions',
        'file_assets',
        'context_caches',
        'execution_targets',
        'routing_policies',
        'async_operations',
        'call_scopes',
        'budget_wallets',
        'budget_holds',
        'budget_receipts',
    ];

    public static function prefix(?Connection $connection = null): TablePrefix
    {
        return TablePrefixResolver::forConnection($connection);
    }

    public static function table(string $noun, ?Connection $connection = null): string
    {
        if (! in_array($noun, self::TABLE_NOUNS, true)) {
            throw new InvalidArgumentException("Unknown ControLlm table noun '{$noun}'.");
        }

        return self::prefix($connection)->table($noun);
    }

    public static function query(Connection $db, string $noun): Builder
    {
        return $db->table(self::table($noun, $db));
    }

    /** @return array<string, string> */
    public static function tables(?Connection $connection = null): array
    {
        $prefix = self::prefix($connection);

        return array_combine(
            self::TABLE_NOUNS,
            array_map($prefix->table(...), self::TABLE_NOUNS),
        );
    }
}
