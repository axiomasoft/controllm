<?php

declare(strict_types=1);

use ControLlm\Database\ControLlmMigration;

return new class extends ControLlmMigration
{
    public function up(): void
    {
        if ($this->anchorExists('providers')) {
            return;
        }

        $p = $this->tablePrefix();
        $providers = $p->table('providers');
        $models = $p->table('models');
        $accounts = $p->table('accounts');
        $quotaSnapshots = $p->table('account_quota_snapshots');
        $pv = $p->value();

        $this->db()->unprepared(<<<SQL
CREATE TABLE {$providers} (
    id                  bigserial PRIMARY KEY,
    code                text NOT NULL UNIQUE CHECK (code ~ '^[a-z0-9][a-z0-9_-]{0,63}$'),
    driver              text NOT NULL CHECK (length(driver) BETWEEN 1 AND 64),
    transport_kind      text NOT NULL CHECK (length(transport_kind) BETWEEN 1 AND 32),
    base_url            text NULL,
    connection_config   jsonb NOT NULL DEFAULT '{}'::jsonb,
    is_active           boolean NOT NULL DEFAULT true,
    created_at          timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at          timestamptz NOT NULL DEFAULT clock_timestamp()
);

CREATE TABLE {$models} (
    id                              bigserial PRIMARY KEY,
    model_key                       text NOT NULL UNIQUE CHECK (model_key ~ '^[a-zA-Z0-9][a-zA-Z0-9._-]{0,127}$'),
    vendor                          text NOT NULL CHECK (length(vendor) BETWEEN 1 AND 32),
    display_name                    text NOT NULL CHECK (length(display_name) BETWEEN 1 AND 128),
    complexity_tier                 text NOT NULL CHECK (length(complexity_tier) BETWEEN 1 AND 32),
    context_window_tokens           integer NOT NULL CHECK (context_window_tokens > 0),
    long_context_threshold_tokens   integer NULL CHECK (long_context_threshold_tokens IS NULL OR long_context_threshold_tokens > 0),
    max_output_tokens               integer NOT NULL CHECK (max_output_tokens > 0),
    allowed_efforts                 jsonb NOT NULL DEFAULT '[]'::jsonb,
    default_effort                  text NULL,
    capabilities                    jsonb NOT NULL DEFAULT '{}'::jsonb,
    pricing                         jsonb NOT NULL,
    knowledge_cutoff_date           date NULL,
    eol_date                        date NULL,
    successor_model_key             text NULL,
    is_active                       boolean NOT NULL DEFAULT true,
    sort_order                      integer NOT NULL DEFAULT 100,
    created_at                      timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at                      timestamptz NOT NULL DEFAULT clock_timestamp()
);
CREATE INDEX {$pv}models_vendor_tier_idx ON {$models} (vendor, complexity_tier, is_active, sort_order);

CREATE TABLE {$accounts} (
    id                              uuid PRIMARY KEY,
    provider_id                     bigint NOT NULL REFERENCES {$providers}(id) ON DELETE RESTRICT,
    execution_via                   text NOT NULL CHECK (length(execution_via) BETWEEN 1 AND 32),
    remote_connection_id            text NULL,
    remote_account_id               uuid NULL,
    remote_provider                 text NULL,
    label                           text NOT NULL UNIQUE CHECK (length(label) BETWEEN 1 AND 128),
    credential_key                  text NULL,
    budget_account_id               text NOT NULL CHECK (length(budget_account_id) BETWEEN 1 AND 128),
    billing_group_id                text NULL,
    billing_mode                    text NOT NULL CHECK (length(billing_mode) BETWEEN 1 AND 32),
    billing_tier                    text NOT NULL DEFAULT 'paid_standard',
    status                          text NOT NULL DEFAULT 'active' CHECK (length(status) BETWEEN 1 AND 32),
    cooldown_until                  timestamptz NULL,
    status_reason                   text NULL,
    max_concurrency                 integer NOT NULL DEFAULT 4 CHECK (max_concurrency >= 1),
    active_inflight                 integer NOT NULL DEFAULT 0 CHECK (active_inflight >= 0),
    credit_deposited_micros         bigint NULL CHECK (credit_deposited_micros IS NULL OR credit_deposited_micros >= 0),
    ledger_spent_micros             bigint NOT NULL DEFAULT 0 CHECK (ledger_spent_micros >= 0),
    ledger_reserved_micros          bigint NOT NULL DEFAULT 0 CHECK (ledger_reserved_micros >= 0),
    provider_reported_spent_micros  bigint NULL CHECK (provider_reported_spent_micros IS NULL OR provider_reported_spent_micros >= 0),
    provider_spend_synced_at        timestamptz NULL,
    daily_budget_micros             bigint NULL CHECK (daily_budget_micros IS NULL OR daily_budget_micros > 0),
    ten_min_spend_guard_micros      bigint NULL CHECK (ten_min_spend_guard_micros IS NULL OR ten_min_spend_guard_micros > 0),
    billing_sync_config             jsonb NULL,
    balance_exhausted_at            timestamptz NULL,
    is_available_remote             boolean NOT NULL DEFAULT true,
    locally_enabled                 boolean NOT NULL DEFAULT true,
    last_synced_at                  timestamptz NULL,
    created_at                      timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_at                      timestamptz NOT NULL DEFAULT clock_timestamp(),
    CONSTRAINT {$pv}accounts_banned_tier_check CHECK (billing_tier IS DISTINCT FROM 'free_noncommercial')
);
CREATE UNIQUE INDEX {$pv}accounts_remote_unique
    ON {$accounts} (remote_connection_id, remote_account_id)
    WHERE remote_connection_id IS NOT NULL AND remote_account_id IS NOT NULL;
CREATE INDEX {$pv}accounts_routing_idx
    ON {$accounts} (execution_via, locally_enabled, is_available_remote, status);
CREATE INDEX {$pv}accounts_billing_group_idx
    ON {$accounts} (billing_group_id)
    WHERE billing_group_id IS NOT NULL;

CREATE TABLE {$quotaSnapshots} (
    account_id                      uuid NOT NULL REFERENCES {$accounts}(id) ON DELETE CASCADE,
    quota_group                     text NOT NULL CHECK (length(quota_group) BETWEEN 1 AND 64),
    window_5h_state                 text NOT NULL DEFAULT 'unknown',
    window_5h_used_fraction         double precision NULL CHECK (window_5h_used_fraction IS NULL OR window_5h_used_fraction BETWEEN 0 AND 1),
    window_5h_resets_at             timestamptz NULL,
    window_7d_state                 text NOT NULL DEFAULT 'unknown',
    window_7d_used_fraction         double precision NULL CHECK (window_7d_used_fraction IS NULL OR window_7d_used_fraction BETWEEN 0 AND 1),
    window_7d_resets_at             timestamptz NULL,
    extra_windows                   jsonb NOT NULL DEFAULT '[]'::jsonb,
    daily_budget_used_micros        bigint NULL CHECK (daily_budget_used_micros IS NULL OR daily_budget_used_micros >= 0),
    daily_budget_limit_micros       bigint NULL CONSTRAINT {$pv}quota_snapshots_daily_limit_check CHECK (daily_budget_limit_micros IS NULL OR daily_budget_limit_micros > 0),
    cooldown_until                  timestamptz NULL,
    probed_at                       timestamptz NULL,
    synced_at                       timestamptz NOT NULL DEFAULT clock_timestamp(),
    PRIMARY KEY (account_id, quota_group)
);
SQL);
    }

    public function down(): void
    {
        $p = $this->tablePrefix();

        $this->db()->unprepared(<<<SQL
DROP TABLE IF EXISTS {$p->table('account_quota_snapshots')};
DROP TABLE IF EXISTS {$p->table('accounts')};
DROP TABLE IF EXISTS {$p->table('models')};
DROP TABLE IF EXISTS {$p->table('providers')};
SQL);
    }
};
