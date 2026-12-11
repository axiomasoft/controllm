<?php

declare(strict_types=1);

namespace ControLlm\Infrastructure\Eloquent;

use ControLlm\Database\SchemaTables;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Override;
use Packman\Attributes\Api;

/**
 * Versioned prompt for an LLM composition step.
 *
 * @property string $scope_key
 * @property string $key
 * @property string $step
 * @property string $content
 * @property int $version
 * @property int $priority
 * @property bool $is_active
 * @property bool $is_protected
 */
#[Api(since: '1.0')]
#[Fillable([
    'scope_key',
    'key',
    'step',
    'content',
    'version',
    'priority',
    'is_active',
])]
final class Prompt extends Model
{
    #[Override]
    public function getTable(): string
    {
        return SchemaTables::table('prompts', $this->getConnection());
    }

    #[Override]
    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'priority' => 'integer',
            'is_active' => 'boolean',
            'is_protected' => 'boolean',
        ];
    }
}
