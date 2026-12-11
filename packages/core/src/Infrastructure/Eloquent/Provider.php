<?php

declare(strict_types=1);

namespace ControLlm\Infrastructure\Eloquent;

use Carbon\CarbonImmutable;
use ControLlm\Database\SchemaTables;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\AsCollection;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Override;
use Packman\Attributes\Api;

/**
 * LLM provider configuration. API keys are never stored in the database — only credential keys.
 *
 * @property int $id
 * @property string $code
 * @property string $driver
 * @property string $transport_kind
 * @property string|null $base_url
 * @property Collection<string, mixed> $connection_config
 * @property bool $is_active
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read EloquentCollection<int, LlmAccount> $accounts
 */
#[Api(since: '1.0')]
#[Fillable([
    'code',
    'driver',
    'transport_kind',
    'base_url',
    'connection_config',
    'is_active',
])]
final class Provider extends Model
{
    #[Override]
    public function getTable(): string
    {
        return SchemaTables::table('providers', $this->getConnection());
    }

    /** @return HasMany<LlmAccount, $this> */
    public function accounts(): HasMany
    {
        return $this->hasMany(LlmAccount::class, 'provider_id');
    }

    #[Override]
    protected function casts(): array
    {
        return [
            'connection_config' => AsCollection::class,
            'is_active' => 'boolean',
        ];
    }
}
