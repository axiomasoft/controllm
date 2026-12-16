<?php

declare(strict_types=1);

namespace ControLlm\Infrastructure\Repositories;

use Carbon\CarbonInterface;
use ControLlm\Configuration\ControLlmOptions;
use ControLlm\Database\SchemaTables;
use ControLlm\Infrastructure\Eloquent\LlmCall;
use ControLlm\Infrastructure\Repositories\Request\ProviderRow;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Packman\Attributes\Api;

/**
 * Generic physical-call reporting. Consumer linkage belongs to the host consumer.
 */
#[Api(since: '1.0')]
final readonly class LlmCallReadRepository
{
    public function __construct(
        private ControLlmOptions $options = new ControLlmOptions,
        private string $timezone = 'UTC',
    ) {}

    /** @return Builder<LlmCall> */
    public function query(): Builder
    {
        $db = $this->db();
        $calls = SchemaTables::table('provider_calls', $db);
        $requests = SchemaTables::table('provider_requests', $db);
        $providers = SchemaTables::table('providers', $db);
        $accounts = SchemaTables::table('accounts', $db);
        $reservations = SchemaTables::table('budget_reservations', $db);
        $periods = SchemaTables::table('budget_periods', $db);

        $billingModeExpr = "COALESCE(NULLIF(q.context_json->>'billing_mode', ''), NULLIF(q.context_json->'options'->>'billing_mode', ''), a.billing_mode)";
        $catalogIdExpr = "COALESCE(NULLIF(q.context_json->>'catalog_account_id', ''), NULLIF(b.pricing_snapshot->>'catalog_account_id', ''))";

        $facts = $db->table("{$calls} as c")
            ->join("{$requests} as q", 'q.logical_request_id', '=', 'c.logical_request_id')
            ->join("{$providers} as p", 'p.id', '=', 'c.provider_id')
            ->join("{$reservations} as b", 'b.id', '=', 'c.reservation_id')
            ->join("{$periods} as t", 't.id', '=', 'b.period_id')
            ->leftJoin(
                "{$accounts} as a",
                'a.id',
                '=',
                $db->raw("CASE WHEN ({$catalogIdExpr}) ~ '^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$' THEN ({$catalogIdExpr})::uuid END"),
            )
            ->select('c.*', 'p.code as provider', 'q.purpose', 't.currency')
            ->selectRaw("{$billingModeExpr} as billing_mode")
            ->selectRaw('c.physical_call_id as id, coalesce(c.sent_at,c.send_claimed_at) as called_at')
            ->selectRaw("CASE WHEN c.usage_status='known' THEN (c.usage->>'uncached_input')::bigint END as prompt_tokens")
            ->selectRaw("CASE WHEN c.usage_status='known' THEN (c.usage->>'cached_input')::bigint END as cached_tokens")
            ->selectRaw("CASE WHEN c.usage_status='known' THEN (c.usage->>'output')::bigint END as completion_tokens")
            ->selectRaw("CASE WHEN c.usage_status='known' THEN (c.usage->>'thinking')::bigint END as thinking_tokens")
            ->selectRaw("CASE WHEN c.usage_status='known' THEN COALESCE((c.usage->>'cache_write_30m')::bigint, 0) END as cache_write_30m_tokens")
            ->selectRaw("CASE WHEN c.usage_status='known' THEN COALESCE((c.usage->>'cache_write_12h')::bigint, 0) END as cache_write_12h_tokens")
            ->selectRaw("CASE WHEN {$billingModeExpr} = 'subscription_quota' THEN 0::bigint ELSE round(coalesce(c.cost_actual,b.settled_amount)*1000000)::bigint END as cost_micros, CASE WHEN {$billingModeExpr} = 'subscription_quota' THEN 0::bigint WHEN b.state='reserved' THEN ceil(b.upper_bound*1000000)::bigint ELSE 0 END as reserved_micros")
            ->selectRaw("c.outcome='success' as success");

        $query = LlmCall::on($this->options->connection);
        $query->getQuery()->fromSub($facts, $calls);

        return $query;
    }

    /**
     * Reporting rounds to integer microcurrency; original numeric(24,8) receipts remain unchanged.
     * Settled spend includes conservative settlements. Unknown usage and retained reserves remain visible.
     *
     * @param  list<string>  $axes
     * @return list<array{day:?string,provider:?string,model:?string,purpose:?string,billing_mode:?string,calls:int,prompt_tokens:int,cached_tokens:int,completion_tokens:int,thinking_tokens:int,cache_write_30m_tokens:int,cache_write_12h_tokens:int,cost_micros:int,unknown_calls:int,reserved_micros:int}>
     */
    public function usageByAxes(CarbonInterface $from, CarbonInterface $to, array $axes, string $currency = 'USD'): array
    {
        if (array_diff($axes, ['day', 'provider', 'model', 'purpose', 'billing_mode']) !== [] || count($axes) !== count(array_unique($axes))
            || preg_match('/^[A-Z]{3}$/D', $currency) !== 1) {
            throw new InvalidArgumentException('Unsupported usage axes or currency.');
        }

        $timezone = $this->timezone !== '' ? $this->timezone : 'UTC';
        $db = $this->db();

        $query = $this->query()->toBase()
            ->where('called_at', '>=', $from->format('Y-m-d H:i:s.uP'))
            ->where('called_at', '<', $to->format('Y-m-d H:i:s.uP'))
            ->where('currency', $currency)
            ->whereRaw("outcome IS DISTINCT FROM 'not_sent'")
            ->selectRaw("count(*) as calls, coalesce(sum(prompt_tokens),0) as prompt_tokens, coalesce(sum(cached_tokens),0) as cached_tokens,
                coalesce(sum(completion_tokens),0) as completion_tokens, coalesce(sum(thinking_tokens),0) as thinking_tokens,
                coalesce(sum(cache_write_30m_tokens),0) as cache_write_30m_tokens, coalesce(sum(cache_write_12h_tokens),0) as cache_write_12h_tokens,
                coalesce(sum(CASE WHEN billing_mode = 'subscription_quota' THEN 0 ELSE cost_micros END),0) as cost_micros,
                count(*) FILTER (WHERE cost_actual IS NULL OR usage_status='unknown') as unknown_calls,
                coalesce(sum(CASE WHEN billing_mode = 'subscription_quota' THEN 0 ELSE reserved_micros END),0) as reserved_micros");

        foreach ($axes as $axis) {
            if ($axis === 'day') {
                $query->selectRaw('(called_at AT TIME ZONE CAST(? AS text))::date as day', [$timezone])->groupBy('day')->orderBy('day');
            } else {
                $query->addSelect($axis)->groupBy($axis)->orderBy($axis);
            }
        }

        $result = [];
        foreach (ProviderRow::all($query->toSql(), $query->getBindings(), $db) as $row) {
            $result[] = [
                'day' => $row->nullableString('day'),
                'provider' => $row->nullableString('provider'),
                'model' => $row->nullableString('model'),
                'purpose' => $row->nullableString('purpose'),
                'billing_mode' => $row->nullableString('billing_mode'),
                'calls' => $row->int('calls'),
                'prompt_tokens' => $row->int('prompt_tokens'),
                'cached_tokens' => $row->int('cached_tokens'),
                'completion_tokens' => $row->int('completion_tokens'),
                'thinking_tokens' => $row->int('thinking_tokens'),
                'cache_write_30m_tokens' => $row->int('cache_write_30m_tokens'),
                'cache_write_12h_tokens' => $row->int('cache_write_12h_tokens'),
                'cost_micros' => $row->int('cost_micros'),
                'unknown_calls' => $row->int('unknown_calls'),
                'reserved_micros' => $row->int('reserved_micros'),
            ];
        }

        return $result;
    }

    private function db(): Connection
    {
        return DB::connection($this->options->connection);
    }
}
