<?php

declare(strict_types=1);

namespace ControLlm\Application\Routing;

use ControLlm\Configuration\LocksOptions;
use InvalidArgumentException;
use Packman\Attributes\Api;

/**
 * Canonical advisory-lock key builder shared by ControLlm and host consumers.
 */
#[Api(since: '1.0')]
final readonly class SpendScopeLockKey
{
    public function __construct(
        private LocksOptions $locks = new LocksOptions,
    ) {}

    public static function for(string $scopeKey, ?LocksOptions $locks = null): string
    {
        $trimmed = trim($scopeKey);
        if ($trimmed === '') {
            throw new InvalidArgumentException('Spend scope key must be non-empty.');
        }

        $prefix = ($locks ?? new LocksOptions)->prefix;

        return $prefix.':scope:'.$trimmed;
    }

    public static function globalBudget(?LocksOptions $locks = null): string
    {
        return ($locks ?? new LocksOptions)->prefix.':global_budget';
    }

    public function scope(string $scopeKey): string
    {
        return self::for($scopeKey, $this->locks);
    }

    public function global(): string
    {
        return self::globalBudget($this->locks);
    }
}
