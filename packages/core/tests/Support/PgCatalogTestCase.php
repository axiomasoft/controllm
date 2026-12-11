<?php

declare(strict_types=1);

namespace ControLlm\Core\Tests\Support;

use ControLlm\Application\Billing\AccountSpendWindowReader;
use ControLlm\Application\Billing\BudgetGuardPolicy;
use ControLlm\Application\Execution\ReceiptPolicies;
use ControLlm\Application\Routing\SmartTargetResolver;
use ControLlm\Configuration\ControLlmOptions;
use ControLlm\Database\SchemaTables;
use ControLlm\Infrastructure\Repositories\Catalog\LlmAccountRepository;
use ControLlm\Infrastructure\Repositories\Catalog\LlmRoutingPolicyRepository;
use ControLlm\Infrastructure\Repositories\Request\CallScopeRepository;
use ControLlm\Infrastructure\Repositories\Request\FinancialReservationRepository;
use ControLlm\Infrastructure\Repositories\Request\RequestRepository;
use ControLlm\Laravel\ControLlmServiceProvider;
use Illuminate\Database\Connection;
use Orchestra\Testbench\TestCase;
use Packman\PackmanServiceProvider;
use Packman\Panels\Laravel\PanelsServiceProvider;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use Packman\Schema\Laravel\SchemaServiceProvider;
use Packman\Schema\Testing\MigratesSchemaSets;
use Packman\Testkit\Support\Database\SuiteDatabaseConnection;
use Packman\Testkit\Support\Database\TestDatabaseGuard;
use RuntimeException;

abstract class PgCatalogTestCase extends TestCase
{
    use MigratesSchemaSets;

    protected Connection $db;

    /** @var list<string> */
    protected array $createdSchemas = [];

    protected string $tablePrefix = 'llm_';

    /** @return list<class-string> */
    protected function getPackageProviders($app): array
    {
        return [
            PackmanServiceProvider::class,
            SchemaServiceProvider::class,
            PluginsServiceProvider::class,
            PanelsServiceProvider::class,
            ControLlmServiceProvider::class,
        ];
    }

    protected function getEnvironmentSetUp($app): void
    {
        $identity = SuiteDatabaseConnection::pgsqlIdentity();
        TestDatabaseGuard::assertDestructiveSafe($identity);

        $app['config']->set('database.default', 'pgsql');
        $app['config']->set('database.connections.pgsql', SuiteDatabaseConnection::laravelPgsqlConfig($identity));
        $app['config']->set('controllm.table_prefix', $this->tablePrefix);
        $app['config']->set('controllm.connection', 'pgsql');
        $app['config']->set('controllm.agenthub.webhook_route_enabled', true);
        $app['config']->set('controllm.agenthub.webhook_secret', 'whsec_test_secret_12345');
        $app['config']->set('controllm_credentials.test_direct_key', 'sk-test-direct-secret');
    }

    protected function setUp(): void
    {
        parent::setUp();

        $identity = SuiteDatabaseConnection::pgsqlIdentity();
        TestDatabaseGuard::assertDestructiveSafe($identity);

        $this->db = $this->app['db']->connection('pgsql');
        $row = $this->db->selectOne('SELECT current_database() AS db');
        if ($row === null || $row->db !== $identity->database) {
            throw new RuntimeException('Refusing PG17 fixture writes outside expected test database '.$identity->database.'.');
        }

        $this->prepareIsolatedSchema($this->tablePrefix);
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->db)) {
                while ($this->db->transactionLevel() > 0) {
                    $this->db->rollBack();
                }

                $this->db->statement('SET search_path TO public');

                foreach (array_reverse($this->createdSchemas) as $schema) {
                    $this->db->statement('DROP SCHEMA IF EXISTS '.$schema.' CASCADE');
                }
            }
        } finally {
            if (isset($this->db)) {
                $this->db->disconnect();
            }
            parent::tearDown();
        }
    }

    protected function prepareIsolatedSchema(string $prefix): string
    {
        $this->app['config']->set('controllm.table_prefix', $prefix);
        $this->app->forgetInstance(ControLlmOptions::class);
        $this->app->singleton(ControLlmOptions::class, fn (): ControLlmOptions => ControLlmOptions::fromArray(
            (array) $this->app['config']->get('controllm', []),
            'controllm',
        ));

        $schema = 'cllm_t_'.bin2hex(random_bytes(8));
        $this->createdSchemas[] = $schema;
        $this->db->statement('CREATE SCHEMA '.$schema);
        $this->db->statement('SET search_path TO '.$schema);
        $this->migrateSchemaSets(['axiomasoft/controllm-core:controllm'], 'pgsql');

        return $schema;
    }

    protected function tbl(string $noun): string
    {
        return SchemaTables::table($noun, $this->db);
    }

    protected function financeRepo(): FinancialReservationRepository
    {
        return $this->app->make(FinancialReservationRepository::class);
    }

    protected function requestRepo(): RequestRepository
    {
        return $this->app->make(RequestRepository::class);
    }

    protected function callScopeRepo(): CallScopeRepository
    {
        return $this->app->make(CallScopeRepository::class);
    }

    protected function resolver(): SmartTargetResolver
    {
        return $this->app->make(SmartTargetResolver::class);
    }

    protected function accountRepo(): LlmAccountRepository
    {
        return $this->app->make(LlmAccountRepository::class);
    }

    protected function policyRepo(): LlmRoutingPolicyRepository
    {
        return $this->app->make(LlmRoutingPolicyRepository::class);
    }

    protected function spendReader(): AccountSpendWindowReader
    {
        return $this->app->make(AccountSpendWindowReader::class);
    }

    protected function receiptPolicies(): ReceiptPolicies
    {
        return $this->app->make(ReceiptPolicies::class);
    }

    protected function budgetPolicy(): BudgetGuardPolicy
    {
        return $this->app->make(BudgetGuardPolicy::class);
    }
}
