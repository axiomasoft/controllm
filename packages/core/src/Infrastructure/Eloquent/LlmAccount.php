<?php

declare(strict_types=1);

namespace ControLlm\Infrastructure\Eloquent;

use Carbon\CarbonImmutable;
use ControLlm\Database\SchemaTables;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Override;
use Packman\Attributes\Api;

/**
 * LLM provider account (Direct API or external gateway CLI/API). Secrets are never stored in DB — only `credential_key`.
 *
 * @property string $id
 * @property int $provider_id
 * @property string $execution_via
 * @property string|null $remote_connection_id
 * @property string|null $remote_account_id
 * @property string|null $remote_provider
 * @property string $label
 * @property string|null $credential_key
 * @property string $budget_account_id
 * @property string|null $billing_group_id
 * @property string $billing_mode
 * @property string $billing_tier
 * @property string $status
 * @property CarbonImmutable|null $cooldown_until
 * @property string|null $status_reason
 * @property int $max_concurrency
 * @property int $active_inflight
 * @property int|null $credit_deposited_micros
 * @property int $ledger_spent_micros
 * @property int $ledger_reserved_micros
 * @property int|null $provider_reported_spent_micros
 * @property CarbonImmutable|null $provider_spend_synced_at
 * @property int|null $daily_budget_micros
 * @property int|null $ten_min_spend_guard_micros
 * @property array<string, mixed>|null $billing_sync_config
 * @property CarbonImmutable|null $balance_exhausted_at
 * @property bool $is_available_remote
 * @property bool $locally_enabled
 * @property CarbonImmutable|null $last_synced_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read Provider $provider
 * @property-read Collection<int, LlmAccountQuotaSnapshot> $quotaSnapshots
 * @property-read Collection<int, ExecutionTarget> $executionTargets
 * @property-read Collection<int, LlmRoutingPolicy> $pinnedRoutingPolicies
 */
#[Api(since: '1.0')]
#[Fillable([
    'id',
    'provider_id',
    'execution_via',
    'remote_connection_id',
    'remote_account_id',
    'remote_provider',
    'label',
    'credential_key',
    'budget_account_id',
    'billing_group_id',
    'billing_mode',
    'billing_tier',
    'status',
    'cooldown_until',
    'status_reason',
    'max_concurrency',
    'active_inflight',
    'credit_deposited_micros',
    'ledger_spent_micros',
    'ledger_reserved_micros',
    'provider_reported_spent_micros',
    'provider_spend_synced_at',
    'daily_budget_micros',
    'ten_min_spend_guard_micros',
    'billing_sync_config',
    'balance_exhausted_at',
    'is_available_remote',
    'locally_enabled',
    'last_synced_at',
])]
final class LlmAccount extends Model
{
    public const string BANNED_BILLING_TIER = 'free_noncommercial';

    /** @var list<string> */
    public const array VERIFIED_PAID_TIERS = [
        'paid_standard',
        'paid_prepay',
        'prepay_paid',
        'paid_tier_1',
        'paid_tier_2',
        'paid_tier_3',
        'paid_enterprise',
    ];

    /** @var list<string> */
    public const array VERIFIED_SUBSCRIPTION_TIERS = [
        'subscription_pro',
        'subscription_plus',
        'subscription_ultra',
        'subscription_team',
        'subscription_enterprise',
    ];

    /** @var array<string, string> */
    public const array BILLING_TIER_LABELS = [
        'paid_standard' => 'Paid Standard',
        'paid_prepay' => 'Paid Prepay',
        'prepay_paid' => 'Prepay Paid',
        'paid_tier_1' => 'Paid Tier 1',
        'paid_tier_2' => 'Paid Tier 2',
        'paid_tier_3' => 'Paid Tier 3',
        'paid_enterprise' => 'Paid Enterprise',
        'subscription_pro' => 'Subscription Pro',
        'subscription_plus' => 'Subscription Plus',
        'subscription_ultra' => 'Subscription Ultra',
        'subscription_team' => 'Subscription Team',
        'subscription_enterprise' => 'Subscription Enterprise',
        'unknown_unverified' => 'Unverified (excluded from auto-selection)',
    ];

    #[Override]
    public $incrementing = false;

    #[Override]
    protected $keyType = 'string';

    #[Override]
    public function getTable(): string
    {
        return SchemaTables::table('accounts', $this->getConnection());
    }

    public static function isVerifiedTierForMode(string $billingMode, string $billingTier): bool
    {
        return match ($billingMode) {
            'subscription_quota' => in_array($billingTier, self::VERIFIED_SUBSCRIPTION_TIERS, true),
            'metered_api' => in_array($billingTier, self::VERIFIED_PAID_TIERS, true),
            default => false,
        };
    }

    public static function assertAllowedBillingTier(string $billingTier): void
    {
        if ($billingTier === self::BANNED_BILLING_TIER) {
            throw new InvalidArgumentException('Free Tier (free_noncommercial) is strictly prohibited for commercial LLM execution.');
        }
    }

    #[Override]
    protected static function booted(): void
    {
        self::creating(static function (self $account): void {
            $id = $account->getAttribute('id');
            if (! is_string($id) || $id === '') {
                $account->id = (string) Str::uuid7();
            }
        });

        self::saving(static function (self $account): void {
            $tier = $account->billing_tier ?? 'paid_standard';
            self::assertAllowedBillingTier($tier);
        });
    }

    /** @return BelongsTo<Provider, $this> */
    public function provider(): BelongsTo
    {
        return $this->belongsTo(Provider::class, 'provider_id');
    }

    /** @return HasMany<LlmAccountQuotaSnapshot, $this> */
    public function quotaSnapshots(): HasMany
    {
        return $this->hasMany(LlmAccountQuotaSnapshot::class, 'account_id');
    }

    /** @return HasMany<ExecutionTarget, $this> */
    public function executionTargets(): HasMany
    {
        return $this->hasMany(ExecutionTarget::class, 'account_id');
    }

    /** @return HasMany<LlmRoutingPolicy, $this> */
    public function pinnedRoutingPolicies(): HasMany
    {
        return $this->hasMany(LlmRoutingPolicy::class, 'pinned_account_id');
    }

    /**
     * Conservative remaining deposit in microUSD (`null` for subscription/non-deposit accounts).
     */
    public function estimatedRemainingMicros(): ?int
    {
        if ($this->billing_mode === 'subscription_quota' || $this->credit_deposited_micros === null) {
            return null;
        }

        $spent = max($this->ledger_spent_micros, $this->provider_reported_spent_micros ?? 0);

        return max(0, $this->credit_deposited_micros - $spent - $this->ledger_reserved_micros);
    }

    /** @param Builder<self> $query */
    public function scopeSelectable(Builder $query): void
    {
        $query->where('locally_enabled', true)
            ->where('is_available_remote', true)
            ->where('status', 'active');
        $query->getQuery()->whereNotIn('billing_tier', [self::BANNED_BILLING_TIER, 'unknown_unverified']);
        $query->where(static function (Builder $cooldownQuery): void {
            $cooldownQuery->getQuery()->whereNull('cooldown_until')
                ->orWhereRaw('cooldown_until <= clock_timestamp()');
        });
        $query->whereHas('provider', static function (Builder $providerQuery): void {
            /** @var Builder<Provider> $providerQuery */
            $providerQuery->where('is_active', true);
        });
    }

    /** @param Builder<self> $query */
    public function scopeRemoteSelectable(Builder $query): void
    {
        $this->scopeSelectable($query);
        $query->getQuery()
            ->where('execution_via', '<>', 'direct_api')
            ->whereRaw("remote_connection_id IS NOT NULL AND remote_connection_id <> ''")
            ->whereRaw("remote_account_id IS NOT NULL AND remote_account_id::text <> ''");
    }

    #[Override]
    protected function casts(): array
    {
        return [
            'provider_id' => 'integer',
            'cooldown_until' => 'immutable_datetime',
            'max_concurrency' => 'integer',
            'active_inflight' => 'integer',
            'credit_deposited_micros' => 'integer',
            'ledger_spent_micros' => 'integer',
            'ledger_reserved_micros' => 'integer',
            'provider_reported_spent_micros' => 'integer',
            'provider_spend_synced_at' => 'immutable_datetime',
            'daily_budget_micros' => 'integer',
            'ten_min_spend_guard_micros' => 'integer',
            'billing_sync_config' => 'array',
            'balance_exhausted_at' => 'immutable_datetime',
            'is_available_remote' => 'boolean',
            'locally_enabled' => 'boolean',
            'last_synced_at' => 'immutable_datetime',
        ];
    }
}
