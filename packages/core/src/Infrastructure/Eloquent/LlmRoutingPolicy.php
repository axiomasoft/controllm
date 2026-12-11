<?php

declare(strict_types=1);

namespace ControLlm\Infrastructure\Eloquent;

use Carbon\CarbonImmutable;
use ControLlm\Database\SchemaTables;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Override;
use Packman\Attributes\Api;

/**
 * LLM routing policy binding `(scope_key, purpose, complexity_tier, priority)` to a model and execution mode.
 *
 * @property int $id
 * @property string $scope_key
 * @property string $purpose
 * @property string $complexity_tier
 * @property int $priority
 * @property int $model_id
 * @property string|null $preferred_execution_via
 * @property string|null $pinned_account_id
 * @property string $input_mode
 * @property string $service_tier
 * @property string|null $effort
 * @property int|null $max_output_tokens
 * @property int|null $max_cost_usd_micros
 * @property array<string, mixed> $criteria
 * @property int $criteria_schema_version
 * @property int $revision
 * @property bool $is_active
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read LlmModel $model
 * @property-read LlmAccount|null $pinnedAccount
 */
#[Api(since: '1.0')]
#[Fillable([
    'scope_key',
    'purpose',
    'complexity_tier',
    'priority',
    'model_id',
    'preferred_execution_via',
    'pinned_account_id',
    'input_mode',
    'service_tier',
    'effort',
    'max_output_tokens',
    'max_cost_usd_micros',
    'criteria',
    'criteria_schema_version',
    'is_active',
])]
final class LlmRoutingPolicy extends Model
{
    #[Override]
    public function getTable(): string
    {
        return SchemaTables::table('routing_policies', $this->getConnection());
    }

    /** @return BelongsTo<LlmModel, $this> */
    public function model(): BelongsTo
    {
        return $this->belongsTo(LlmModel::class, 'model_id');
    }

    /** @return BelongsTo<LlmAccount, $this> */
    public function pinnedAccount(): BelongsTo
    {
        return $this->belongsTo(LlmAccount::class, 'pinned_account_id');
    }

    /** @param Builder<self> $query */
    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }

    public function minPages(): ?int
    {
        $value = $this->criteria['min_pages'] ?? null;

        return is_int($value) ? $value : null;
    }

    public function maxPages(): ?int
    {
        $value = $this->criteria['max_pages'] ?? null;

        return is_int($value) ? $value : null;
    }

    public function requiresRawPdfVision(): bool
    {
        return ($this->criteria['requires_raw_pdf_vision'] ?? false) === true;
    }

    #[Override]
    protected function casts(): array
    {
        return [
            'priority' => 'integer',
            'model_id' => 'integer',
            'max_output_tokens' => 'integer',
            'max_cost_usd_micros' => 'integer',
            'criteria' => 'array',
            'criteria_schema_version' => 'integer',
            'revision' => 'integer',
            'is_active' => 'boolean',
        ];
    }
}
