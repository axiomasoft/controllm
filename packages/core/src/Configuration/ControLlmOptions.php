<?php

declare(strict_types=1);

namespace ControLlm\Configuration;

use InvalidArgumentException;
use Override;
use Packman\Attributes\Api;
use Packman\Config\Contracts\OptionsFactory;
use Packman\Config\Data\TablePrefix;
use Packman\Config\Laravel\ConfigurationValidator;

/**
 * Immutable compiled root configuration snapshot for `axiomasoft/controllm-core`.
 */
#[Api(since: '1.0')]
final readonly class ControLlmOptions implements OptionsFactory
{
    /** @var list<string> */
    private const array TOP_KEYS = [
        'connection',
        'table_prefix',
        'logging',
        'receipts',
        'wire',
        'agenthub',
        'routing',
        'billing',
        'locks',
    ];

    public function __construct(
        public string $connection = 'pgsql',
        public TablePrefix $tablePrefix = new TablePrefix('llm_'),
        public LoggingOptions $logging = new LoggingOptions,
        public ReceiptsOptions $receipts = new ReceiptsOptions,
        public WireOptions $wire = new WireOptions,
        public AgentHubOptions $agenthub = new AgentHubOptions,
        public RoutingOptions $routing = new RoutingOptions,
        public BillingOptions $billing = new BillingOptions,
        public LocksOptions $locks = new LocksOptions,
    ) {}

    /** @param array<array-key, mixed> $config */
    #[Override]
    public static function fromArray(array $config, string $path = 'controllm'): self
    {
        $validator = new ConfigurationValidator;
        $validator->rejectUnknownKeys($config, self::TOP_KEYS, $path);

        $connection = $config['connection'] ?? 'pgsql';
        if (! is_string($connection) || trim($connection) === '') {
            $validator->add($path.'.connection', 'must be a non-empty database connection name');
            $connection = 'pgsql';
        }

        $tablePrefix = new TablePrefix('llm_');
        try {
            $tablePrefix = TablePrefix::fromArrayValue($config['table_prefix'] ?? 'llm_', $path.'.table_prefix');
        } catch (InvalidArgumentException $exception) {
            $validator->add($path.'.table_prefix', $exception->getMessage());
        }

        $validator->failIfAny();

        return new self(
            connection: $connection,
            tablePrefix: $tablePrefix,
            logging: LoggingOptions::fromArray(self::subArray($config, 'logging', $path), $path.'.logging'),
            receipts: ReceiptsOptions::fromArray(self::subArray($config, 'receipts', $path), $path.'.receipts'),
            wire: WireOptions::fromArray(self::subArray($config, 'wire', $path), $path.'.wire'),
            agenthub: AgentHubOptions::fromArray(self::subArray($config, 'agenthub', $path), $path.'.agenthub'),
            routing: RoutingOptions::fromArray(self::subArray($config, 'routing', $path), $path.'.routing'),
            billing: BillingOptions::fromArray(self::subArray($config, 'billing', $path), $path.'.billing'),
            locks: LocksOptions::fromArray(self::subArray($config, 'locks', $path), $path.'.locks'),
        );
    }

    /**
     * @param  array<array-key, mixed>  $config
     * @return array<array-key, mixed>
     */
    private static function subArray(array $config, string $key, string $path): array
    {
        $value = $config[$key] ?? [];
        if (! is_array($value)) {
            $validator = new ConfigurationValidator;
            $validator->add("{$path}.{$key}", 'must be an array');
            $validator->failIfAny();

            return [];
        }

        return $value;
    }
}
