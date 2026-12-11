<?php

declare(strict_types=1);

namespace ControLlm\Database\Factories;

use ControLlm\Infrastructure\Eloquent\Prompt;
use Illuminate\Database\Eloquent\Factories\Factory;
use Override;

/**
 * @extends Factory<Prompt>
 */
final class PromptFactory extends Factory
{
    protected $model = Prompt::class;

    /** @return array<string, mixed> */
    #[Override]
    public function definition(): array
    {
        return [
            'scope_key' => 'default',
            'key' => 'system_prompt',
            'step' => 'extract',
            'content' => 'Follow the schema strictly.',
            'version' => 1,
            'priority' => 0,
            'is_active' => true,
            'is_protected' => true,
        ];
    }
}
