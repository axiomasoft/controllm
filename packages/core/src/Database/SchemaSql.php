<?php

declare(strict_types=1);

namespace ControLlm\Database;

use Packman\Attributes\Api;
use Packman\Config\Data\TablePrefix;

/**
 * Canonical PostgreSQL trigger and guard DDL generator shared by package migrations and host adoption.
 */
#[Api(since: '1.0')]
final class SchemaSql
{
    public static function requestIdentityGuard(TablePrefix $prefix): string
    {
        $p = $prefix->value();
        $requests = $prefix->table('provider_requests');
        $calls = $prefix->table('provider_calls');
        $reservations = $prefix->table('budget_reservations');
        $actions = $prefix->table('financial_actions');

        return <<<SQL
CREATE OR REPLACE FUNCTION {$p}request_identity_guard() RETURNS trigger LANGUAGE plpgsql AS \$\$
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'Financial provenance is immutable' USING ERRCODE = '23514';
    END IF;
    IF TG_TABLE_NAME = '{$requests}' THEN
        IF (to_jsonb(OLD) - ARRAY['state','request_epoch','reservation_amount']) IS DISTINCT FROM
           (to_jsonb(NEW) - ARRAY['state','request_epoch','reservation_amount']) THEN
            RAISE EXCEPTION 'Logical request identity is immutable' USING ERRCODE = '23514';
        END IF;
    ELSIF TG_TABLE_NAME = '{$calls}' THEN
        IF (to_jsonb(OLD) - ARRAY['send_claimed_at','sent_at','response_at','resolved_model_version','http_status','finish_reason','usage_status','usage','usage_schema_version','cost_actual','receipt_state','receipt_key','receipt_hash','receipt_schema_version','outcome','charge_evidence','failure_code','timeout_phase']) IS DISTINCT FROM
           (to_jsonb(NEW) - ARRAY['send_claimed_at','sent_at','response_at','resolved_model_version','http_status','finish_reason','usage_status','usage','usage_schema_version','cost_actual','receipt_state','receipt_key','receipt_hash','receipt_schema_version','outcome','charge_evidence','failure_code','timeout_phase'])
           OR (OLD.send_claimed_at IS NOT NULL AND OLD.send_claimed_at IS DISTINCT FROM NEW.send_claimed_at)
           OR (OLD.receipt_state = 'verified' AND OLD IS DISTINCT FROM NEW) THEN
            RAISE EXCEPTION 'Physical call identity/receipt is immutable' USING ERRCODE = '23514';
        END IF;
    ELSIF TG_TABLE_NAME = '{$reservations}' THEN
        IF (to_jsonb(OLD) - ARRAY['state','settled_amount']) IS DISTINCT FROM (to_jsonb(NEW) - ARRAY['state','settled_amount'])
            OR (OLD.state = 'settled' AND OLD IS DISTINCT FROM NEW AND NOT EXISTS (
                SELECT 1 FROM {$actions} a WHERE a.physical_call_id = NEW.operation_id AND a.action = 'receipt_reconciliation'
                AND (a.details->>'previous_amount')::numeric = OLD.settled_amount AND (a.details->>'settled_amount')::numeric = NEW.settled_amount
            )) THEN
            RAISE EXCEPTION 'Financial reservation identity is immutable' USING ERRCODE = '23514';
        END IF;
    ELSIF TG_TABLE_NAME = '{$actions}' THEN
        RAISE EXCEPTION 'Financial actions are append-only' USING ERRCODE = '23514';
    ELSE
        RAISE EXCEPTION 'controllm: identity guard attached to unexpected table %', TG_TABLE_NAME USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END \$\$;
CREATE OR REPLACE TRIGGER {$p}request_identity BEFORE UPDATE OR DELETE ON {$requests} FOR EACH ROW EXECUTE FUNCTION {$p}request_identity_guard();
CREATE OR REPLACE TRIGGER {$p}call_identity BEFORE UPDATE OR DELETE ON {$calls} FOR EACH ROW EXECUTE FUNCTION {$p}request_identity_guard();
CREATE OR REPLACE TRIGGER {$p}financial_action_immutable BEFORE UPDATE OR DELETE ON {$actions} FOR EACH ROW EXECUTE FUNCTION {$p}request_identity_guard();
CREATE OR REPLACE TRIGGER {$p}reservation_immutable BEFORE UPDATE OR DELETE ON {$reservations} FOR EACH ROW EXECUTE FUNCTION {$p}request_identity_guard();
SQL;
    }

    public static function routingPolicyRevision(TablePrefix $prefix): string
    {
        $p = $prefix->value();
        $table = $prefix->table('routing_policies');

        return <<<SQL
CREATE OR REPLACE FUNCTION {$p}routing_policy_revision() RETURNS trigger LANGUAGE plpgsql AS \$\$
BEGIN
    IF (to_jsonb(NEW) - ARRAY['revision','updated_at']) IS DISTINCT FROM (to_jsonb(OLD) - ARRAY['revision','updated_at']) THEN
        NEW.revision := OLD.revision + 1;
    ELSE
        NEW.revision := OLD.revision;
    END IF;
    RETURN NEW;
END \$\$;
CREATE OR REPLACE TRIGGER {$p}routing_policy_revision BEFORE UPDATE ON {$table} FOR EACH ROW EXECUTE FUNCTION {$p}routing_policy_revision();
SQL;
    }

    public static function callScopeGuard(TablePrefix $prefix): string
    {
        $p = $prefix->value();
        $table = $prefix->table('call_scopes');

        return <<<SQL
CREATE OR REPLACE FUNCTION {$p}call_scope_guard() RETURNS trigger LANGUAGE plpgsql AS \$\$
BEGIN
    IF TG_OP = 'DELETE' THEN
        IF OLD.spend_scope_key IS NOT NULL THEN
            RAISE EXCEPTION 'controllm: spend scope is immutable' USING ERRCODE = '23514';
        END IF;
        RETURN OLD;
    END IF;
    IF OLD.spend_scope_key IS NOT NULL AND NEW.spend_scope_key IS DISTINCT FROM OLD.spend_scope_key THEN
        RAISE EXCEPTION 'controllm: spend scope is immutable' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END \$\$;
CREATE OR REPLACE TRIGGER {$p}call_scope_guard BEFORE UPDATE OR DELETE ON {$table} FOR EACH ROW EXECUTE FUNCTION {$p}call_scope_guard();
SQL;
    }

    public static function budgetWalletGuard(TablePrefix $prefix): string
    {
        $p = $prefix->value();
        $wallets = $prefix->table('budget_wallets');

        return <<<SQL
CREATE OR REPLACE FUNCTION {$p}budget_wallet_guard() RETURNS trigger LANGUAGE plpgsql AS \$\$
BEGIN
    IF OLD.closed OR (NEW.wallet_id, NEW.tenant_ref, NEW.product_code, NEW.slot_key, NEW.billing_period,
        NEW.tariff, NEW.currency, NEW.rounding_mode, NEW.input_ticks, NEW.output_ticks)
        IS DISTINCT FROM
       (OLD.wallet_id, OLD.tenant_ref, OLD.product_code, OLD.slot_key, OLD.billing_period,
        OLD.tariff, OLD.currency, OLD.rounding_mode, OLD.input_ticks, OLD.output_ticks)
    THEN
        RAISE EXCEPTION 'immutable wallet terms' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END \$\$;
CREATE OR REPLACE TRIGGER {$p}budget_wallet_guard BEFORE UPDATE ON {$wallets} FOR EACH ROW EXECUTE FUNCTION {$p}budget_wallet_guard();
SQL;
    }

    public static function budgetHistoryGuard(TablePrefix $prefix): string
    {
        $p = $prefix->value();
        $holds = $prefix->table('budget_holds');
        $receipts = $prefix->table('budget_receipts');

        return <<<SQL
CREATE OR REPLACE FUNCTION {$p}budget_history_guard() RETURNS trigger LANGUAGE plpgsql AS \$\$
BEGIN
    IF TG_OP = 'UPDATE' AND TG_TABLE_NAME = '{$holds}' THEN
        IF (OLD.reservation_id, OLD.wallet_id, OLD.held_minor) =
           (NEW.reservation_id, NEW.wallet_id, NEW.held_minor) AND (
            (OLD.state = 'HELD' AND NEW.state IN ('EXPIRED','DISPATCHING')) OR
            (OLD.state = 'DISPATCHING' AND NEW.state IN ('SETTLED','PARTIALLY_SETTLED','PENDING_RECONCILIATION')) OR
            (OLD.state = 'PENDING_RECONCILIATION' AND NEW.state IN ('SETTLED','RELEASED'))
        ) THEN
            RETURN NEW;
        END IF;
    END IF;
    RAISE EXCEPTION 'invalid budget history change' USING ERRCODE = '23514';
END \$\$;
CREATE OR REPLACE TRIGGER {$p}budget_hold_guard BEFORE UPDATE OR DELETE ON {$holds} FOR EACH ROW EXECUTE FUNCTION {$p}budget_history_guard();
CREATE OR REPLACE TRIGGER {$p}budget_receipt_guard BEFORE UPDATE OR DELETE ON {$receipts} FOR EACH ROW EXECUTE FUNCTION {$p}budget_history_guard();
SQL;
    }
}
