<?php

declare(strict_types=1);

namespace ControLlm\Configuration;

use Override;
use Packman\Attributes\Api;
use Packman\Config\Contracts\OptionsFactory;
use Packman\Config\Laravel\ConfigurationValidator;

/**
 * Immutable HTTP wire and timeout configuration for `axiomasoft/controllm-core`.
 */
#[Api(since: '1.0')]
final readonly class WireOptions implements OptionsFactory
{
    /** @param list<string> $allowedPrivateHosts */
    public function __construct(
        public string $boundaryPrefix = 'controllm-',
        public int $connectTimeoutSeconds = 10,
        public int $totalTimeoutSeconds = 120,
        public array $allowedPrivateHosts = [],
        public int $jobTimeoutSeconds = 300,
    ) {}

    /** @param array<array-key, mixed> $config */
    #[Override]
    public static function fromArray(array $config, string $path = 'controllm.wire'): self
    {
        $validator = new ConfigurationValidator;
        $validator->rejectUnknownKeys($config, ['boundary_prefix', 'connect_timeout_seconds', 'total_timeout_seconds', 'job_timeout_seconds', 'allowed_private_hosts'], $path);

        $boundaryPrefix = $config['boundary_prefix'] ?? 'controllm-';
        if (! is_string($boundaryPrefix) || trim($boundaryPrefix) === '') {
            $validator->add($path.'.boundary_prefix', 'must be a non-empty string');
            $boundaryPrefix = 'controllm-';
        }

        $connectTimeout = $config['connect_timeout_seconds'] ?? 10;
        if (! is_int($connectTimeout) || $connectTimeout < 1) {
            $validator->add($path.'.connect_timeout_seconds', 'must be a positive integer');
            $connectTimeout = 10;
        }

        $totalTimeout = $config['total_timeout_seconds'] ?? 120;
        if (! is_int($totalTimeout) || $totalTimeout < $connectTimeout) {
            $validator->add($path.'.total_timeout_seconds', 'must be an integer >= connect_timeout_seconds');
            $totalTimeout = 120;
        }

        $jobTimeout = $config['job_timeout_seconds'] ?? 300;
        if (! is_int($jobTimeout) || $jobTimeout < 1) {
            $validator->add($path.'.job_timeout_seconds', 'must be a positive integer');
            $jobTimeout = 300;
        }

        $allowedPrivateHosts = [];
        $rawHosts = $config['allowed_private_hosts'] ?? [];
        if (! is_array($rawHosts)) {
            $validator->add($path.'.allowed_private_hosts', 'must be a list of hostnames');
        } else {
            foreach ($rawHosts as $idx => $host) {
                if (! is_string($host) || trim($host) === '') {
                    $validator->add($path.".allowed_private_hosts.{$idx}", 'must be a non-empty hostname');
                } else {
                    $allowedPrivateHosts[] = trim($host);
                }
            }
        }

        $validator->failIfAny();

        return new self(
            boundaryPrefix: $boundaryPrefix,
            connectTimeoutSeconds: $connectTimeout,
            totalTimeoutSeconds: $totalTimeout,
            allowedPrivateHosts: $allowedPrivateHosts,
            jobTimeoutSeconds: $jobTimeout,
        );
    }
}
