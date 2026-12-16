<?php

declare(strict_types=1);

use ControLlm\Database\ControLlmMigration;
use ControLlm\Database\SchemaSql;

return new class extends ControLlmMigration
{
    public function up(): void
    {
        if ($this->anchorExists('budget_wallets')) {
            return;
        }

        $p = $this->tablePrefix();
        $pv = $p->value();
        $wallets = $p->table('budget_wallets');
        $holds = $p->table('budget_holds');
        $receipts = $p->table('budget_receipts');

        $this->db()->unprepared(<<<SQL
CREATE TABLE {$wallets} (
    wallet_id text NOT NULL,
    tenant_ref text NOT NULL,
    product_code text NOT NULL,
    slot_key text NOT NULL,
    billing_period date NOT NULL,
    tariff text NOT NULL,
    currency text NOT NULL,
    rounding_mode text NOT NULL DEFAULT 'Floor',
    input_ticks bigint NOT NULL,
    output_ticks bigint NOT NULL,
    cap_minor bigint NOT NULL,
    reserved_minor bigint NOT NULL DEFAULT 0,
    spent_minor bigint NOT NULL DEFAULT 0,
    closed boolean NOT NULL DEFAULT false,
    carry_ticks bigint NOT NULL DEFAULT 0,
    CONSTRAINT {$pv}budget_wallets_pkey PRIMARY KEY (wallet_id),
    CONSTRAINT {$pv}budget_wallets_tenant_check CHECK (tenant_ref <> ''),
    CONSTRAINT {$pv}budget_wallets_product_check CHECK (product_code <> ''),
    CONSTRAINT {$pv}budget_wallets_slot_check CHECK (slot_key <> ''),
    CONSTRAINT {$pv}budget_wallets_currency_check CHECK (currency ~ '^[A-Z]{3}\$'),
    CONSTRAINT {$pv}budget_wallets_rounding_check CHECK (rounding_mode = 'Floor'),
    CONSTRAINT {$pv}budget_wallets_ticks_check CHECK (input_ticks >= 0 AND output_ticks >= 0),
    CONSTRAINT {$pv}budget_wallets_amounts_check CHECK (cap_minor >= 0 AND reserved_minor >= 0 AND spent_minor >= 0),
    CONSTRAINT {$pv}budget_wallets_carry_check CHECK (carry_ticks BETWEEN 0 AND 2999999),
    CONSTRAINT {$pv}budget_wallets_closed_check CHECK (NOT closed OR (reserved_minor = 0 AND carry_ticks = 0)),
    CONSTRAINT {$pv}budget_wallets_cap_check CHECK (spent_minor + reserved_minor <= cap_minor)
);

CREATE TABLE {$holds} (
    reservation_id text NOT NULL,
    wallet_id text NOT NULL,
    held_minor bigint NOT NULL,
    state text NOT NULL,
    CONSTRAINT {$pv}budget_holds_pkey PRIMARY KEY (reservation_id),
    CONSTRAINT {$pv}budget_holds_id_check CHECK (reservation_id ~ '^ail_[0-7][0-9A-HJKMNP-TV-Z]{25}\$'),
    CONSTRAINT {$pv}budget_holds_wallet_fk FOREIGN KEY (wallet_id) REFERENCES {$wallets}(wallet_id),
    CONSTRAINT {$pv}budget_holds_minor_check CHECK (held_minor > 0),
    CONSTRAINT {$pv}budget_holds_state_check CHECK (state IN ('HELD','EXPIRED','DISPATCHING','SETTLED','PARTIALLY_SETTLED','PENDING_RECONCILIATION','RELEASED'))
);

CREATE TABLE {$receipts} (
    idempotency_key uuid NOT NULL,
    reservation_id text NOT NULL,
    phase text NOT NULL,
    fingerprint text NOT NULL,
    state text NOT NULL,
    debit_minor bigint NOT NULL,
    debt_minor bigint NOT NULL,
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    CONSTRAINT {$pv}budget_receipts_pkey PRIMARY KEY (idempotency_key),
    CONSTRAINT {$pv}budget_receipts_hold_fk FOREIGN KEY (reservation_id) REFERENCES {$holds}(reservation_id),
    CONSTRAINT {$pv}budget_receipts_debit_check CHECK (debit_minor >= 0 AND debt_minor >= 0),
    CONSTRAINT {$pv}budget_receipts_res_phase_uniq UNIQUE (reservation_id, phase)
);
SQL);

        $this->db()->unprepared(SchemaSql::budgetWalletGuard($p));
        $this->db()->unprepared(SchemaSql::budgetHistoryGuard($p));
    }

    public function down(): void
    {
        $p = $this->tablePrefix();
        $pv = $p->value();

        $this->db()->unprepared(<<<SQL
DROP TABLE IF EXISTS {$p->table('budget_receipts')};
DROP TABLE IF EXISTS {$p->table('budget_holds')};
DROP TABLE IF EXISTS {$p->table('budget_wallets')};
DROP FUNCTION IF EXISTS {$pv}budget_history_guard();
DROP FUNCTION IF EXISTS {$pv}budget_wallet_guard();
SQL);
    }
};
