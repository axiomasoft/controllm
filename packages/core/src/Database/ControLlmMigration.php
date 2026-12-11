<?php

declare(strict_types=1);

namespace ControLlm\Database;

use ControLlm\Configuration\ControLlmOptions;
use ControLlm\Laravel\TablePrefixResolver;
use Illuminate\Container\Container;
use Override;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Packman\Config\Data\TablePrefix;
use Packman\Schema\Data\Compiler\TableNames;
use Packman\Schema\Laravel\PackmanMigration;

/**
 * Base migration for ControLlm schema sets extending {@see PackmanMigration}.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
abstract class ControLlmMigration extends PackmanMigration
{
    #[Override]
    public function getConnection(): ?string
    {
        $container = Container::getInstance();

        if ($container->bound(TableNames::class)) {
            $schemaConnection = parent::getConnection();

            if ($schemaConnection !== null) {
                return $schemaConnection;
            }
        }

        if ($container->bound(ControLlmOptions::class)) {
            return $container->make(ControLlmOptions::class)->connection;
        }

        return 'pgsql';
    }

    protected function tablePrefix(): TablePrefix
    {
        return TablePrefixResolver::forConnection($this->db());
    }

    protected function tableName(string $noun): string
    {
        return $this->tablePrefix()->table($noun);
    }

    protected function anchorExists(string ...$nouns): bool
    {
        $schema = $this->schema();

        foreach ($nouns as $noun) {
            if ($schema->hasTable($this->tableName($noun))) {
                return true;
            }
        }

        return false;
    }
}
