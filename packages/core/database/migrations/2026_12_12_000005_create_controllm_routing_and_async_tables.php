<?php

declare(strict_types=1);

use ControLlm\Database\ControLlmMigration;
use ControLlm\Database\SchemaSql;

return new class extends ControLlmMigration
{
    public function up(): void
    {
        if ($this->anchorExists('execution_targets')) {
            return;
        }

        $p = $this->tablePrefix();
        $pv = $p->value();
        $accounts = $p->table('accounts');
        $models = $p->table('models');
        $calls = $p->table('provider_calls');
        $targets = $p->table('execution_targets');
        $policies = $p->table('routing_policies');
        $asyncOps = $p->table('async_operations');

        $this->db()->unprepared(<<<SQL
CREATE TABLE {$targets} (
    id                          uuid PRIMARY KEY,
    account_id                  uuid NOT NULL REFERENCES {$accounts}(id) ON DELETE CASCADE,
    model_id                    bigint NOT NULL REFERENCES {$models}(id) ON DELETE RESTRICT,
    remote_model_id             text NOT NULL CHECK (length(remote_model_id) BETWEEN 1 AND 128),
    quota_group                 text NOT NULL CHECK (length(quota_group) BETWEEN 1 AND 64),
    allowed_efforts             jsonb NOT NULL DEFAULT '[]'::jsonb,
    default_effort              text NULL,
    context_window_override     integer NULL CHECK (context_window_override IS NULL OR context_window_override > 0),
    capabilities_override       jsonb NOT NULL DEFAULT '{}'::jsonb,
    pricing_override            jsonb NULL,
    availability                text NOT NULL DEFAULT 'ready' CHECK (length(availability) BETWEEN 1 AND 32),
    cooldown_until              timestamptz NULL,
    priority                    integer NOT NULL DEFAULT 100,
    catalog_revision            bigint NULL,
    is_available_remote         boolean NOT NULL DEFAULT true,
    locally_enabled             boolean NOT NULL DEFAULT true,
    synced_at                   timestamptz NOT NULL DEFAULT clock_timestamp(),
    created_at                  timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at                  timestamptz NOT NULL DEFAULT clock_timestamp(),
    UNIQUE (account_id, model_id)
);

CREATE INDEX {$pv}execution_targets_route_idx
    ON {$targets} (model_id, locally_enabled, is_available_remote, availability, priority);

CREATE TABLE {$policies} (
    id                          bigserial PRIMARY KEY,
    scope_key                   text NOT NULL CHECK (length(scope_key) BETWEEN 1 AND 64),
    purpose                     text NOT NULL CHECK (length(purpose) BETWEEN 1 AND 64),
    complexity_tier             text NOT NULL DEFAULT 'any' CHECK (length(complexity_tier) BETWEEN 1 AND 32),
    priority                    integer NOT NULL DEFAULT 0,
    model_id                    bigint NOT NULL REFERENCES {$models}(id) ON DELETE RESTRICT,
    preferred_execution_via     text NULL,
    pinned_account_id           uuid NULL REFERENCES {$accounts}(id) ON DELETE SET NULL,
    input_mode                  text NOT NULL CHECK (length(input_mode) BETWEEN 1 AND 64),
    service_tier                text NOT NULL DEFAULT 'standard',
    effort                      text NULL,
    max_output_tokens           integer NULL CHECK (max_output_tokens IS NULL OR max_output_tokens > 0),
    max_cost_usd_micros         bigint NULL CHECK (max_cost_usd_micros IS NULL OR max_cost_usd_micros > 0),
    criteria                    jsonb NOT NULL DEFAULT '{}'::jsonb,
    criteria_schema_version     smallint NOT NULL DEFAULT 1,
    revision                    bigint NOT NULL DEFAULT 1,
    is_active                   boolean NOT NULL DEFAULT true,
    created_at                  timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at                  timestamptz NOT NULL DEFAULT clock_timestamp(),
    CONSTRAINT {$pv}routing_policies_criteria_schema_version_check CHECK (criteria_schema_version = 1),
    CONSTRAINT {$pv}routing_policies_criteria_check CHECK (
        jsonb_typeof(criteria) = 'object'
        AND CASE WHEN criteria ? 'min_pages' THEN jsonb_typeof(criteria->'min_pages') = 'number' AND (criteria->>'min_pages') ~ '^[0-9]{1,9}$' ELSE true END
        AND CASE WHEN criteria ? 'max_pages' THEN jsonb_typeof(criteria->'max_pages') = 'number' AND (criteria->>'max_pages') ~ '^[0-9]{1,9}$' ELSE true END
        AND CASE WHEN criteria ? 'requires_raw_pdf_vision' THEN jsonb_typeof(criteria->'requires_raw_pdf_vision') = 'boolean' ELSE true END
        AND CASE WHEN (criteria->>'min_pages') ~ '^[0-9]{1,9}$' AND (criteria->>'max_pages') ~ '^[0-9]{1,9}$'
                 THEN (criteria->>'min_pages')::int <= (criteria->>'max_pages')::int ELSE true END
    ),
    CONSTRAINT {$pv}routing_policies_scope_uq UNIQUE NULLS NOT DISTINCT (scope_key, purpose, complexity_tier, priority)
);

CREATE INDEX {$pv}routing_policies_lookup_idx
    ON {$policies} (scope_key, purpose, complexity_tier, is_active, priority);

CREATE TABLE {$asyncOps} (
    physical_call_id uuid PRIMARY KEY REFERENCES {$calls}(physical_call_id) ON DELETE RESTRICT,
    connection_id text NOT NULL,
    operation_kind text NOT NULL DEFAULT 'agenthub_job',
    idempotency_key text NOT NULL UNIQUE,
    request_sha256 bytea NOT NULL CHECK (octet_length(request_sha256) = 32),
    remote_file_id uuid NULL,
    remote_job_id text NULL,
    remote_status text NOT NULL DEFAULT 'submitting',
    poll_attempts integer NOT NULL DEFAULT 0 CHECK (poll_attempts >= 0),
    next_poll_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    deadline_at timestamptz NOT NULL,
    last_http_status smallint NULL,
    last_error_code text NULL,
    webhook_received_at timestamptz NULL,
    last_webhook_event_id uuid NULL,
    webhook_event_ids jsonb NOT NULL DEFAULT '[]'::jsonb,
    terminal_receipt_body text NULL CHECK (octet_length(terminal_receipt_body) <= 1048576),
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at timestamptz NOT NULL DEFAULT clock_timestamp()
);

CREATE INDEX {$pv}async_operations_poll_idx
    ON {$asyncOps} (remote_status, next_poll_at)
    WHERE remote_status IN ('submitting', 'queued', 'ingesting', 'running', 'validating', 'repairing');

CREATE UNIQUE INDEX {$pv}async_operations_remote_job_unique
    ON {$asyncOps} (connection_id, remote_job_id)
    WHERE remote_job_id IS NOT NULL;
SQL);

        $this->db()->unprepared(SchemaSql::routingPolicyRevision($p));
    }

    public function down(): void
    {
        $p = $this->tablePrefix();
        $pv = $p->value();

        $this->db()->unprepared(<<<SQL
DROP TABLE IF EXISTS {$p->table('async_operations')};
DROP TABLE IF EXISTS {$p->table('routing_policies')};
DROP FUNCTION IF EXISTS {$pv}routing_policy_revision();
DROP TABLE IF EXISTS {$p->table('execution_targets')};
SQL);
    }
};
