<?php

declare(strict_types=1);

use ControLlm\Database\ControLlmMigration;
use Illuminate\Database\Schema\Blueprint;

return new class extends ControLlmMigration
{
    public function up(): void
    {
        if ($this->anchorExists('prompts')) {
            return;
        }

        $p = $this->tablePrefix();
        $tableName = $p->table('prompts');
        $uniqueName = $p->value().'prompts_scope_key_key_version_unique';

        $this->schema()->create($tableName, function (Blueprint $table) use ($uniqueName): void {
            $table->id();

            $table->text('scope_key');
            $table->text('key');
            $table->text('step');
            $table->text('content');
            $table->integer('version');
            $table->integer('priority')->default(0);
            $table->boolean('is_active')->default(true);
            $table->boolean('is_protected')->default(false);

            $table->timestamps();

            $table->unique(['scope_key', 'key', 'version'], $uniqueName);
        });
    }

    public function down(): void
    {
        $this->schema()->dropIfExists($this->tableName('prompts'));
    }
};
