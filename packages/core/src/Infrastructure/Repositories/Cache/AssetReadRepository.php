<?php

declare(strict_types=1);

namespace ControLlm\Infrastructure\Repositories\Cache;

use ControLlm\Configuration\ControLlmOptions;
use ControLlm\Database\SchemaTables;
use ControLlm\Infrastructure\Repositories\Request\ProviderRow;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Packman\Attributes\Api;

/**
 * Read-only reporting queries for active provider context caches and cache hits.
 */
#[Api(since: '1.0')]
final readonly class AssetReadRepository
{
    public function __construct(
        private ControLlmOptions $options = new ControLlmOptions,
    ) {}

    /** @return list<ProviderRow> */
    public function activeCaches(): array
    {
        $db = $this->db();
        $caches = SchemaTables::table('context_caches', $db);
        $providers = SchemaTables::table('providers', $db);

        return ProviderRow::all(
            "SELECT p.code AS provider,a.account_id,a.api_surface,a.model,a.provider_name,a.expires_at
             FROM {$caches} a JOIN {$providers} p ON p.id=a.provider_id
             WHERE a.creation_state='active' AND a.expires_at>clock_timestamp() ORDER BY a.expires_at,a.id LIMIT 200",
            connection: $db,
        );
    }

    /** @return list<ProviderRow> */
    public function cacheHits(int $hours): array
    {
        $db = $this->db();
        $calls = SchemaTables::table('provider_calls', $db);
        $requests = SchemaTables::table('provider_requests', $db);

        return ProviderRow::all(
            "SELECT r.purpose,count(*) AS calls,
             sum((c.usage->>'uncached_input')::bigint) AS prompt_tokens,sum((c.usage->>'cached_input')::bigint) AS cached_tokens
             FROM {$calls} c JOIN {$requests} r ON r.logical_request_id=c.logical_request_id
             WHERE coalesce(c.sent_at,c.send_claimed_at)>=clock_timestamp()-(? * interval '1 hour') AND c.usage_status='known'
             GROUP BY r.purpose ORDER BY r.purpose",
            [$hours],
            $db,
        );
    }

    private function db(): Connection
    {
        return DB::connection($this->options->connection);
    }
}
