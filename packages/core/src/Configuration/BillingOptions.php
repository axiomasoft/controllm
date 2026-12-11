<?php

declare(strict_types=1);

namespace ControLlm\Configuration;

use Override;
use Packman\Attributes\Api;
use Packman\Config\Contracts\OptionsFactory;
use Packman\Config\Laravel\ConfigurationValidator;

/**
 * Immutable billing and reconciliation configuration for `axiomasoft/controllm-core`.
 */
#[Api(since: '1.0')]
final readonly class BillingOptions implements OptionsFactory
{
    public function __construct(
        public string $currency = 'USD',
        public ?string $exportDirectory = null,
    ) {}

    /** @param array<array-key, mixed> $config */
    #[Override]
    public static function fromArray(array $config, string $path = 'controllm.billing'): self
    {
        $validator = new ConfigurationValidator;
        $validator->rejectUnknownKeys($config, ['currency', 'export_directory'], $path);

        $currency = $config['currency'] ?? 'USD';
        if (! is_string($currency) || preg_match('/\A[A-Z]{3}\z/', $currency) !== 1) {
            $validator->add($path.'.currency', 'must be a 3-letter uppercase ISO currency code');
            $currency = 'USD';
        }

        $exportDirectory = $config['export_directory'] ?? null;
        if ($exportDirectory !== null && (! is_string($exportDirectory) || trim($exportDirectory) === '')) {
            $validator->add($path.'.export_directory', 'must be null or a non-empty directory path');
            $exportDirectory = null;
        }

        $validator->failIfAny();

        return new self(currency: $currency, exportDirectory: $exportDirectory);
    }
}
