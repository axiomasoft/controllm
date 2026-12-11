<?php

declare(strict_types=1);

namespace ControLlm\Database\Factories;

use ControLlm\Infrastructure\Eloquent\LlmModel;
use Illuminate\Database\Eloquent\Factories\Factory;
use Override;

/**
 * @extends Factory<LlmModel>
 */
final class LlmModelFactory extends Factory
{
    protected $model = LlmModel::class;

    /** @return array<string, mixed> */
    #[Override]
    public function definition(): array
    {
        return [
            'model_key' => 'gpt-6.1-terra',
            'vendor' => 'openai',
            'display_name' => 'GPT-6.1 Terra',
            'complexity_tier' => 'low',
            'context_window_tokens' => 1_050_000,
            'long_context_threshold_tokens' => 272_000,
            'max_output_tokens' => 128_000,
            'allowed_efforts' => ['none', 'low', 'medium', 'high'],
            'default_effort' => 'low',
            'capabilities' => [
                'wire_protocol' => 'responses',
                'native_json_schema' => true,
                'strict_json_schema' => true,
                'raw_pdf_vision' => true,
                'supports_attachments' => true,
                'allows_free_tier_commercial' => false,
            ],
            'pricing' => [
                'schema_version' => 2,
                'currency' => 'USD',
                'input_per_1m' => 1_000_000,
                'cached_input_per_1m' => 50_000,
                'output_per_1m' => 5_000_000,
                'thinking_per_1m' => 5_000_000,
                'thinking_included_in_output' => true,
            ],
            'is_active' => true,
            'sort_order' => 20,
        ];
    }
}
