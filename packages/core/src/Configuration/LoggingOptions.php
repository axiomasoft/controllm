<?php

declare(strict_types=1);

namespace ControLlm\Configuration;

use Override;
use Packman\Attributes\Api;
use Packman\Config\Contracts\OptionsFactory;
use Packman\Config\Laravel\ConfigurationValidator;

/**
 * Immutable logging configuration for `axiomasoft/controllm-core`.
 */
#[Api(since: '1.0')]
final readonly class LoggingOptions implements OptionsFactory
{
    public function __construct(
        public ?string $channel = null,
    ) {}

    /** @param array<array-key, mixed> $config */
    #[Override]
    public static function fromArray(array $config, string $path = 'controllm.logging'): self
    {
        $validator = new ConfigurationValidator;
        $validator->rejectUnknownKeys($config, ['channel'], $path);

        $channel = $config['channel'] ?? null;
        if ($channel !== null && (! is_string($channel) || trim($channel) === '')) {
            $validator->add($path.'.channel', 'must be null or a non-empty log channel name');
            $channel = null;
        }

        $validator->failIfAny();

        return new self(channel: $channel);
    }
}
