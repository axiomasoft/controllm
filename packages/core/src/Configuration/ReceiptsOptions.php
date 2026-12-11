<?php

declare(strict_types=1);

namespace ControLlm\Configuration;

use Override;
use Packman\Attributes\Api;
use Packman\Config\Contracts\OptionsFactory;
use Packman\Config\Laravel\ConfigurationValidator;

/**
 * Immutable receipt storage configuration for `axiomasoft/controllm-core`.
 */
#[Api(since: '1.0')]
final readonly class ReceiptsOptions implements OptionsFactory
{
    public function __construct(
        public string $disk = 'local',
        public string $prefix = 'llm-receipts/v2',
    ) {}

    /** @param array<array-key, mixed> $config */
    #[Override]
    public static function fromArray(array $config, string $path = 'controllm.receipts'): self
    {
        $validator = new ConfigurationValidator;
        $validator->rejectUnknownKeys($config, ['disk', 'prefix'], $path);

        $disk = $config['disk'] ?? 'local';
        if (! is_string($disk) || trim($disk) === '') {
            $validator->add($path.'.disk', 'must be a non-empty filesystem disk name');
            $disk = 'local';
        }

        $prefix = $config['prefix'] ?? 'llm-receipts/v2';
        if (! is_string($prefix) || trim($prefix) === '') {
            $validator->add($path.'.prefix', 'must be a non-empty receipt key prefix');
            $prefix = 'llm-receipts/v2';
        }

        $validator->failIfAny();

        return new self(disk: $disk, prefix: $prefix);
    }
}
