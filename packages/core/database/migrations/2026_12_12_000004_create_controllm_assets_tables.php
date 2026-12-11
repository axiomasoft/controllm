<?php

declare(strict_types=1);

use ControLlm\Database\ControLlmMigration;

return new class extends ControLlmMigration
{
    public function up(): void
    {
        if ($this->anchorExists('file_assets')) {
            return;
        }

        $p = $this->tablePrefix();
        $pv = $p->value();
        $providers = $p->table('providers');
        $calls = $p->table('provider_calls');
        $fileAssets = $p->table('file_assets');
        $contextCaches = $p->table('context_caches');

        $this->db()->unprepared(<<<SQL
CREATE TABLE {$fileAssets} (
    id uuid PRIMARY KEY,
    provider_id bigint NOT NULL REFERENCES {$providers}(id),
    account_id text NOT NULL,
    api_surface text NOT NULL,
    content_hash bytea NOT NULL CHECK (octet_length(content_hash) = 32),
    mime text NOT NULL,
    provider_uri text NULL,
    remote_file_id text NULL,
    file_size_bytes bigint NULL CHECK (file_size_bytes IS NULL OR file_size_bytes > 0),
    state text NOT NULL,
    expires_at timestamptz NULL,
    creation_token uuid NULL REFERENCES {$calls}(physical_call_id),
    creation_lease_until timestamptz NULL,
    CHECK ((creation_token IS NULL) = (creation_lease_until IS NULL)),
    CHECK (state NOT IN ('PROCESSING','ACTIVE') OR (provider_uri IS NOT NULL AND expires_at IS NOT NULL)),
    CONSTRAINT {$pv}file_assets_identity_uq UNIQUE (provider_id, account_id, api_surface, content_hash, mime)
);

CREATE TABLE {$contextCaches} (
    id uuid PRIMARY KEY,
    provider_id bigint NOT NULL REFERENCES {$providers}(id),
    account_id text NOT NULL,
    api_surface text NOT NULL,
    model text NOT NULL,
    system_hash bytea NOT NULL CHECK (octet_length(system_hash) = 32),
    schema_tool_policy_hash bytea NOT NULL CHECK (octet_length(schema_tool_policy_hash) = 32),
    representation_hash bytea NOT NULL CHECK (octet_length(representation_hash) = 32),
    content_ordering_hash bytea NOT NULL CHECK (octet_length(content_ordering_hash) = 32),
    provider_name text NULL,
    expires_at timestamptz NULL,
    creation_state text NOT NULL,
    creation_token uuid NULL REFERENCES {$calls}(physical_call_id),
    creation_lease_until timestamptz NULL,
    cost numeric(24,8) NOT NULL CHECK (cost >= 0),
    CHECK ((creation_token IS NULL) = (creation_lease_until IS NULL)),
    CHECK (creation_state <> 'active' OR (provider_name IS NOT NULL AND expires_at IS NOT NULL)),
    CONSTRAINT {$pv}context_caches_identity_uq UNIQUE (provider_id, account_id, api_surface, model, system_hash, schema_tool_policy_hash, representation_hash, content_ordering_hash)
);
SQL);
    }

    public function down(): void
    {
        $p = $this->tablePrefix();

        $this->db()->unprepared(<<<SQL
DROP TABLE IF EXISTS {$p->table('context_caches')};
DROP TABLE IF EXISTS {$p->table('file_assets')};
SQL);
    }
};
