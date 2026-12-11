<?php

declare(strict_types=1);

use ControLlm\Database\ControLlmMigration;
use ControLlm\Database\SchemaSql;

return new class extends ControLlmMigration
{
    public function up(): void
    {
        if ($this->anchorExists('call_scopes', 'provider_call_states')) {
            return;
        }

        $p = $this->tablePrefix();
        $pv = $p->value();
        $calls = $p->table('provider_calls');
        $scopes = $p->table('call_scopes');

        $this->db()->unprepared(<<<SQL
CREATE TABLE {$scopes} (
    physical_call_id uuid NOT NULL,
    spend_scope_key text NULL,
    provider_state jsonb NULL,
    expires_at timestamptz NULL,
    created_at timestamptz NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at timestamptz NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT {$pv}call_scopes_pkey PRIMARY KEY (physical_call_id),
    CONSTRAINT {$pv}call_scopes_physical_call_id_foreign FOREIGN KEY (physical_call_id) REFERENCES {$calls}(physical_call_id) ON DELETE CASCADE,
    CONSTRAINT {$pv}call_scopes_spend_scope_key_check CHECK (spend_scope_key IS NULL OR char_length(spend_scope_key) BETWEEN 1 AND 255),
    CONSTRAINT {$pv}call_scopes_expiry_check CHECK (expires_at IS NULL OR provider_state IS NOT NULL)
);

CREATE INDEX {$pv}call_scopes_spend_scope_key_idx
    ON {$scopes} (spend_scope_key)
    WHERE spend_scope_key IS NOT NULL;

CREATE INDEX {$pv}call_scopes_expires_at_idx
    ON {$scopes} (expires_at)
    WHERE expires_at IS NOT NULL;
SQL);

        $this->db()->unprepared(SchemaSql::callScopeGuard($p));
    }

    public function down(): void
    {
        $p = $this->tablePrefix();
        $pv = $p->value();

        $this->db()->unprepared(<<<SQL
DROP TABLE IF EXISTS {$p->table('call_scopes')};
DROP FUNCTION IF EXISTS {$pv}call_scope_guard();
SQL);
    }
};
