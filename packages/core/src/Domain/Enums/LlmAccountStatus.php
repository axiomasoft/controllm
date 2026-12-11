<?php

declare(strict_types=1);

namespace ControLlm\Domain\Enums;

use Packman\Attributes\Api;

#[Api(since: '1.0')]
enum LlmAccountStatus: string
{
    case Active = 'active';
    case BalanceExhausted = 'balance_exhausted';
    case SpendLimitExceeded = 'spend_limit_exceeded';
    case QuotaExhausted = 'quota_exhausted';
    case AuthExpired = 'auth_expired';
    case Disabled = 'disabled';

    public function isSelectable(): bool
    {
        return $this === self::Active;
    }

    public function label(): string
    {
        return match ($this) {
            self::Active => 'Active',
            self::BalanceExhausted => 'Balance exhausted',
            self::SpendLimitExceeded => 'Spend limit exceeded',
            self::QuotaExhausted => 'Quota exhausted',
            self::AuthExpired => 'Auth expired',
            self::Disabled => 'Disabled',
        };
    }
}
