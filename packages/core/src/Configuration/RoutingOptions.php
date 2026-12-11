<?php

declare(strict_types=1);

namespace ControLlm\Configuration;

use Override;
use Packman\Attributes\Api;
use Packman\Config\Contracts\OptionsFactory;
use Packman\Config\Laravel\ConfigurationValidator;

/**
 * Immutable target routing configuration for `axiomasoft/controllm-core`.
 */
#[Api(since: '1.0')]
final readonly class RoutingOptions implements OptionsFactory
{
    /** @param list<string> $paidFallbackExemptPurposes */
    public function __construct(
        public array $paidFallbackExemptPurposes = [],
        public int $maxFailoverAttempts = 3,
        public string $aliasConflict = 'throw',
    ) {}

    /** @param array<array-key, mixed> $config */
    #[Override]
    public static function fromArray(array $config, string $path = 'controllm.routing'): self
    {
        $validator = new ConfigurationValidator;
        $validator->rejectUnknownKeys($config, ['paid_fallback_exempt_purposes', 'max_failover_attempts', 'alias_conflict'], $path);

        $exemptPurposes = [];
        $rawExempt = $config['paid_fallback_exempt_purposes'] ?? [];
        if (! is_array($rawExempt)) {
            $validator->add($path.'.paid_fallback_exempt_purposes', 'must be a list of purpose keys');
        } else {
            foreach ($rawExempt as $idx => $purpose) {
                if (! is_string($purpose) || trim($purpose) === '') {
                    $validator->add($path.".paid_fallback_exempt_purposes.{$idx}", 'must be a non-empty string');
                } else {
                    $exemptPurposes[] = trim($purpose);
                }
            }
        }

        $maxFailover = $config['max_failover_attempts'] ?? 3;
        if (! is_int($maxFailover) || $maxFailover < 1 || $maxFailover > 10) {
            $validator->add($path.'.max_failover_attempts', 'must be an integer between 1 and 10');
            $maxFailover = 3;
        }

        $aliasConflict = $config['alias_conflict'] ?? 'throw';
        if (! is_string($aliasConflict) || ! in_array($aliasConflict, ['throw', 'first'], true)) {
            $validator->add($path.'.alias_conflict', 'must be "throw" or "first"');
            $aliasConflict = 'throw';
        }

        $validator->failIfAny();

        return new self(
            paidFallbackExemptPurposes: $exemptPurposes,
            maxFailoverAttempts: $maxFailover,
            aliasConflict: $aliasConflict,
        );
    }
}
