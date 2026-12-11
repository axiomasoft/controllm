<?php

declare(strict_types=1);

namespace ControLlm\Diagnostics;

use Closure;
use ControLlm\Configuration\ControLlmOptions;
use ControLlm\Database\PackageSchema;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\DatabaseManager;
use Override;
use Packman\Attributes\Api;
use Packman\Attributes\Internal;
use Packman\Doctor\Contracts\DoctorCheck;
use Packman\Doctor\Data\DoctorContext;
use Packman\Doctor\Data\DoctorFinding;
use Throwable;

/**
 * Packman doctor check verifying ControLlm configuration, timeout invariants (S-6),
 * database connection wiring, and explicit ownership of the 17 ControLlm tables.
 */
#[Api(since: '1.0')]
final readonly class ControLlmDoctorCheck implements DoctorCheck
{
    public const int REQUIRED_JOB_TIMEOUT_BUFFER_SECONDS = 30;

    /** @param (Closure(): ControLlmOptions)|null $optionsResolver */
    public function __construct(
        private ?Repository $config = null,
        private ?DatabaseManager $db = null,
        private ?ControLlmOptions $options = null,
        private ?Closure $optionsResolver = null,
    ) {}

    #[Override]
    public function key(): string
    {
        return 'controllm.runtime.configuration';
    }

    #[Override]
    public function title(): string
    {
        return 'ControLlm schema, wire timeout bounds, and database capabilities';
    }

    /** @return list<DoctorFinding> */
    #[Override]
    public function run(DoctorContext $context): array
    {
        return $this->diagnose()['findings'];
    }

    /**
     * @internal
     *
     * @return array{
     *     findings: list<DoctorFinding>,
     *     configuration_valid: bool,
     *     missing_tables: list<string>,
     * }
     */
    #[Internal]
    public function diagnose(): array
    {
        $findings = [];
        [$options, $configFinding] = $this->resolveOptions();

        if ($configFinding !== null) {
            $findings[] = $configFinding;

            return [
                'findings' => $findings,
                'configuration_valid' => false,
                'missing_tables' => [],
            ];
        }

        if (! $options instanceof ControLlmOptions) {
            return [
                'findings' => $findings,
                'configuration_valid' => false,
                'missing_tables' => [],
            ];
        }

        $configurationValid = true;

        $minimumJobTimeout = $options->wire->totalTimeoutSeconds + self::REQUIRED_JOB_TIMEOUT_BUFFER_SECONDS;
        if ($options->wire->jobTimeoutSeconds < $minimumJobTimeout) {
            $configurationValid = false;
            $findings[] = DoctorFinding::error(
                code: 'controllm.doctor.wire_job_timeout_too_short',
                message: sprintf(
                    'Configured controllm.wire.job_timeout_seconds (%d) must be >= total_timeout_seconds + %ds (%d) to prevent worker termination mid-request.',
                    $options->wire->jobTimeoutSeconds,
                    self::REQUIRED_JOB_TIMEOUT_BUFFER_SECONDS,
                    $minimumJobTimeout,
                ),
                remediation: sprintf('Set controllm.wire.job_timeout_seconds >= %d or lower total_timeout_seconds.', $minimumJobTimeout),
                evidence: [
                    'total_timeout_seconds' => $options->wire->totalTimeoutSeconds,
                    'job_timeout_seconds' => $options->wire->jobTimeoutSeconds,
                    'minimum_job_timeout_seconds' => $minimumJobTimeout,
                ],
            );
        }

        if ($this->config !== null) {
            $defaultQueue = $this->config->get('queue.default');
            if (is_string($defaultQueue) && $defaultQueue !== '') {
                $retryAfter = $this->config->get("queue.connections.{$defaultQueue}.retry_after");
                if (is_int($retryAfter) && $retryAfter < $minimumJobTimeout) {
                    $configurationValid = false;
                    $findings[] = DoctorFinding::error(
                        code: 'controllm.doctor.queue_retry_after_too_short',
                        message: sprintf(
                            'Configured queue connection "%s" retry_after (%d) must be >= total_timeout_seconds + %ds (%d).',
                            $defaultQueue,
                            $retryAfter,
                            self::REQUIRED_JOB_TIMEOUT_BUFFER_SECONDS,
                            $minimumJobTimeout,
                        ),
                        remediation: sprintf('Increase queue.connections.%s.retry_after to at least %d.', $defaultQueue, $minimumJobTimeout),
                        evidence: [
                            'queue_connection' => $defaultQueue,
                            'retry_after' => $retryAfter,
                            'minimum_job_timeout_seconds' => $minimumJobTimeout,
                        ],
                    );
                }
            }
        }

        $connectionDefined = $this->config === null
            || is_array($this->config->get('database.connections.'.$options->connection));

        if (! $connectionDefined) {
            $findings[] = DoctorFinding::error(
                code: 'controllm.doctor.missing_connection',
                message: sprintf('Configured ControLlm database connection "%s" is not defined in database.connections.', $options->connection),
                remediation: 'Define the named PostgreSQL connection in config/database.php or update controllm.connection.',
                evidence: ['connection' => $options->connection],
            );
        }

        $missingTables = [];
        if ($connectionDefined && $this->db !== null) {
            try {
                $connection = $this->db->connection($options->connection);
                $schema = $connection->getSchemaBuilder();
                foreach (PackageSchema::TABLE_NOUNS as $noun) {
                    $table = $options->tablePrefix->table($noun);
                    if (! $schema->hasTable($table)) {
                        $missingTables[] = $table;
                    }
                }

                if ($missingTables !== []) {
                    $findings[] = DoctorFinding::error(
                        code: 'controllm.doctor.schema_unhealthy',
                        message: 'ControLlm database schema tables are incomplete.',
                        remediation: 'Ensure the host has loaded ControLlmSchemaSets::migrationsPath() and applied migrations.',
                        evidence: [
                            'missing_table_count' => count($missingTables),
                            'missing_tables' => implode(', ', $missingTables),
                            'table_prefix' => $options->tablePrefix->value(),
                        ],
                    );
                }
            } catch (Throwable) {
                $findings[] = DoctorFinding::error(
                    code: 'controllm.doctor.schema_unreachable',
                    message: 'Unable to verify ControLlm database schema capabilities.',
                    remediation: 'Ensure the configured PostgreSQL connection is reachable and migrations have been applied.',
                    evidence: ['connection' => $options->connection],
                );
            }
        }

        if ($findings === []) {
            $findings = [
                DoctorFinding::ok(
                    code: 'controllm.doctor.healthy',
                    message: 'ControLlm options, wire/job timeout invariants, and PostgreSQL schema capabilities are healthy.',
                    evidence: [
                        'connection' => $options->connection,
                        'table_prefix' => $options->tablePrefix->value(),
                        'total_timeout_seconds' => $options->wire->totalTimeoutSeconds,
                        'job_timeout_seconds' => $options->wire->jobTimeoutSeconds,
                    ],
                ),
            ];
        }

        return [
            'findings' => $findings,
            'configuration_valid' => $configurationValid,
            'missing_tables' => $missingTables,
        ];
    }

    /** @return array{0: ?ControLlmOptions, 1: ?DoctorFinding} */
    private function resolveOptions(): array
    {
        if ($this->options !== null) {
            return [$this->options, null];
        }

        if ($this->optionsResolver !== null) {
            try {
                return [($this->optionsResolver)(), null];
            } catch (Throwable) {
                return [
                    null,
                    DoctorFinding::error(
                        code: 'controllm.doctor.invalid_configuration',
                        message: 'Configured ControLlm options failed schema validation.',
                        remediation: 'Fix invalid entries under config/controllm.php.',
                    ),
                ];
            }
        }

        return [
            null,
            DoctorFinding::error(
                code: 'controllm.doctor.options_unbound',
                message: 'ControLlmOptions could not be resolved from the application container.',
                remediation: 'Ensure ControLlmServiceProvider is registered.',
            ),
        ];
    }
}
