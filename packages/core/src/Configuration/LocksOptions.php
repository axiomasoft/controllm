<?php

declare(strict_types=1);

namespace ControLlm\Configuration;

use Override;
use Packman\Attributes\Api;
use Packman\Config\Contracts\OptionsFactory;
use Packman\Config\Laravel\ConfigurationValidator;

/**
 * Immutable PostgreSQL advisory lock prefix configuration for `axiomasoft/controllm-core`.
 */
#[Api(since: '1.0')]
final readonly class LocksOptions implements OptionsFactory
{
    public function __construct(
        public string $prefix = 'controllm',
    ) {}

    /** @param array<array-key, mixed> $config */
    #[Override]
    public static function fromArray(array $config, string $path = 'controllm.locks'): self
    {
        $validator = new ConfigurationValidator;
        $validator->rejectUnknownKeys($config, ['prefix'], $path);

        $prefix = $config['prefix'] ?? 'controllm';
        if (! is_string($prefix) || trim($prefix) === '') {
            $validator->add($path.'.prefix', 'must be a non-empty lock key prefix');
            $prefix = 'controllm';
        }

        $validator->failIfAny();

        return new self(prefix: $prefix);
    }
}
