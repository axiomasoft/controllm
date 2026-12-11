<?php

declare(strict_types=1);

use ControLlm\Database\ControLlmMigration;
use ControLlm\Database\SchemaSql;

return new class extends ControLlmMigration
{
    public function up(): void
    {
        if ($this->anchorExists('provider_requests')) {
            return;
        }

        $p = $this->tablePrefix();
        $pv = $p->value();
        $providers = $p->table('providers');
        $budgetAccounts = $p->table('budget_accounts');
        $budgetPeriods = $p->table('budget_periods');
        $requests = $p->table('provider_requests');
        $calls = $p->table('provider_calls');
        $reservations = $p->table('budget_reservations');
        $actions = $p->table('financial_actions');

        $this->db()->unprepared(<<<SQL
CREATE TABLE {$budgetAccounts} (
    account_id text NOT NULL,
    currency text NOT NULL CHECK (currency ~ '^[A-Z]{3}$'),
    unknown_count_threshold bigint NOT NULL DEFAULT 1 CHECK (unknown_count_threshold >= 1),
    hard_exposure_cap numeric(24,8) NULL CHECK (hard_exposure_cap >= 0),
    policy_version bigint NOT NULL DEFAULT 1 CHECK (policy_version >= 1),
    policy_actor text NOT NULL,
    policy_reason text NOT NULL,
    PRIMARY KEY (account_id, currency),
    UNIQUE (account_id)
);

CREATE TABLE {$budgetPeriods} (
    id uuid PRIMARY KEY,
    account_id text NOT NULL,
    currency text NOT NULL,
    period_start timestamptz NOT NULL,
    period_end timestamptz NOT NULL,
    cap numeric(24,8) NOT NULL CHECK (cap >= 0),
    spent numeric(24,8) NOT NULL DEFAULT 0 CHECK (spent >= 0),
    reserved numeric(24,8) NOT NULL DEFAULT 0 CHECK (reserved >= 0),
    CHECK (period_end > period_start),
    CHECK (spent + reserved <= cap),
    CONSTRAINT {$pv}budget_periods_acct_cur_win_uq UNIQUE (account_id, currency, period_start, period_end),
    FOREIGN KEY (account_id, currency) REFERENCES {$budgetAccounts}(account_id, currency)
);

CREATE TABLE {$requests} (
    logical_request_id uuid PRIMARY KEY,
    logical_key bytea NOT NULL UNIQUE CHECK (octet_length(logical_key) = 32),
    recipe_hash bytea NOT NULL CHECK (octet_length(recipe_hash) = 32),
    input_hash bytea NOT NULL CHECK (octet_length(input_hash) = 32),
    purpose text NOT NULL,
    semantic_reask_ordinal bigint NOT NULL CHECK (semantic_reask_ordinal BETWEEN 0 AND 5),
    replay_intent_id uuid NOT NULL,
    replay_of uuid NULL REFERENCES {$requests}(logical_request_id),
    command_id uuid NULL UNIQUE,
    replay_actor text NULL,
    replay_reason text NULL,
    state text NOT NULL,
    request_epoch bigint NOT NULL CHECK (request_epoch >= 1),
    idempotency_key text NULL,
    consumer_correlation_id text NOT NULL,
    reservation_amount numeric(24,8) NOT NULL DEFAULT 0 CHECK (reservation_amount >= 0),
    context_json jsonb NOT NULL,
    context_schema_version smallint NOT NULL CHECK (context_schema_version = 1),
    max_physical_attempts bigint NOT NULL CHECK (max_physical_attempts BETWEEN 1 AND 10),
    CHECK ((replay_of IS NULL) = (command_id IS NULL)),
    CHECK ((command_id IS NULL) = (replay_actor IS NULL)),
    CHECK ((command_id IS NULL) = (replay_reason IS NULL))
);

CREATE TABLE {$calls} (
    physical_call_id uuid PRIMARY KEY,
    logical_request_id uuid NOT NULL REFERENCES {$requests}(logical_request_id),
    ordinal bigint NOT NULL CHECK (ordinal >= 1),
    provider_id bigint NOT NULL REFERENCES {$providers}(id),
    account_id text NOT NULL,
    api_surface text NOT NULL,
    model text NOT NULL,
    resolved_model_version text NULL,
    request_epoch bigint NOT NULL CHECK (request_epoch >= 1),
    owner_attempt_id uuid NOT NULL,
    owner_work_generation bigint NOT NULL CHECK (owner_work_generation >= 1),
    send_authorization_token uuid NOT NULL,
    send_claimed_at timestamptz NULL,
    sent_at timestamptz NULL,
    response_at timestamptz NULL,
    wire_fingerprint bytea NULL CHECK (octet_length(wire_fingerprint) = 32),
    http_status smallint NULL CHECK (http_status BETWEEN 100 AND 599),
    finish_reason text NULL,
    usage_status text NOT NULL,
    usage jsonb NULL,
    usage_schema_version smallint NULL CHECK (usage_schema_version > 0),
    cost_estimate numeric(24,8) NOT NULL CHECK (cost_estimate >= 0),
    cost_actual numeric(24,8) NULL CHECK (cost_actual >= 0),
    receipt_id uuid NULL UNIQUE,
    receipt_state text NOT NULL,
    receipt_upload_key text NOT NULL UNIQUE,
    receipt_disk text NULL,
    receipt_key text NULL,
    receipt_hash bytea NULL CHECK (octet_length(receipt_hash) = 32),
    receipt_schema_version smallint NULL CHECK (receipt_schema_version = 1),
    reservation_id uuid NOT NULL UNIQUE,
    outcome text NULL,
    charge_evidence text NULL,
    failure_code text NULL,
    timeout_phase text NULL,
    CONSTRAINT {$pv}provider_calls_failure_code_check CHECK (failure_code IS NULL OR failure_code ~ '^[a-z][a-z0-9_.]{0,63}$'),
    CONSTRAINT {$pv}provider_calls_timeout_phase_check CHECK (timeout_phase IS NULL OR timeout_phase IN ('connect','tls','response','unknown')),
    CHECK ((usage IS NULL) = (usage_schema_version IS NULL)),
    CHECK ((receipt_key IS NULL) = (receipt_hash IS NULL)),
    CHECK ((receipt_key IS NULL) = (receipt_schema_version IS NULL)),
    CHECK ((receipt_state = 'verified') = (receipt_key IS NOT NULL)),
    CHECK (receipt_state NOT IN ('verified','unknown') OR send_claimed_at IS NOT NULL),
    CHECK (receipt_state <> 'not_sent' OR (send_claimed_at IS NULL AND cost_actual = 0)),
    CHECK (receipt_key IS NULL OR receipt_key = receipt_upload_key),
    UNIQUE (logical_request_id, ordinal),
    UNIQUE (physical_call_id, logical_request_id)
);

CREATE TABLE {$reservations} (
    id uuid PRIMARY KEY,
    operation_id uuid NOT NULL UNIQUE REFERENCES {$calls}(physical_call_id),
    period_id uuid NOT NULL REFERENCES {$budgetPeriods}(id),
    upper_bound numeric(24,8) NOT NULL CHECK (upper_bound >= 0),
    state text NOT NULL,
    settled_amount numeric(24,8) NULL,
    pricing_snapshot jsonb NOT NULL,
    pricing_snapshot_schema_version smallint NOT NULL CONSTRAINT {$pv}budget_res_pricing_ver_check CHECK (pricing_snapshot_schema_version >= 1),
    CHECK ((state = 'settled') = (settled_amount IS NOT NULL)),
    CHECK (settled_amount BETWEEN 0 AND upper_bound),
    UNIQUE (id, operation_id)
);

ALTER TABLE {$calls} ADD CONSTRAINT {$pv}provider_calls_reservation_fk
    FOREIGN KEY (reservation_id, physical_call_id) REFERENCES {$reservations}(id, operation_id) DEFERRABLE INITIALLY DEFERRED;

CREATE INDEX {$pv}provider_calls_account_idx ON {$calls} (account_id, logical_request_id);
CREATE INDEX {$pv}provider_calls_send_time_idx ON {$calls} (coalesce(sent_at, send_claimed_at));
CREATE INDEX {$pv}budget_reservations_period_state_idx ON {$reservations} (period_id, state);
CREATE INDEX {$pv}provider_requests_unknown_state_idx ON {$requests} (logical_request_id) WHERE state IN ('unknown', 'abandoned_unknown');

CREATE TABLE {$actions} (
    id uuid PRIMARY KEY,
    account_id text NOT NULL,
    currency text NOT NULL,
    physical_call_id uuid NULL REFERENCES {$calls}(physical_call_id),
    action text NOT NULL,
    actor text NOT NULL CHECK (length(actor) > 0),
    reason text NOT NULL CHECK (length(reason) > 0),
    details jsonb NOT NULL,
    details_schema_version smallint NOT NULL CHECK (details_schema_version = 1),
    occurred_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    FOREIGN KEY (account_id, currency) REFERENCES {$budgetAccounts}(account_id, currency)
);
SQL);

        $this->db()->unprepared(SchemaSql::requestIdentityGuard($p));
    }

    public function down(): void
    {
        $p = $this->tablePrefix();
        $pv = $p->value();

        $this->db()->unprepared(<<<SQL
DROP TABLE IF EXISTS {$p->table('financial_actions')};
ALTER TABLE IF EXISTS {$p->table('provider_calls')} DROP CONSTRAINT IF EXISTS {$pv}provider_calls_reservation_fk;
DROP TABLE IF EXISTS {$p->table('budget_reservations')};
DROP TABLE IF EXISTS {$p->table('provider_calls')};
DROP TABLE IF EXISTS {$p->table('provider_requests')};
DROP TABLE IF EXISTS {$p->table('budget_periods')};
DROP TABLE IF EXISTS {$p->table('budget_accounts')};
DROP FUNCTION IF EXISTS {$pv}request_identity_guard();
SQL);
    }
};
