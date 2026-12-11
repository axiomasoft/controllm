<?php

declare(strict_types=1);

namespace ControLlm\Database\Factories;

use ControLlm\Infrastructure\Eloquent\Provider;
use Illuminate\Database\Eloquent\Factories\Factory;
use Override;

/**
 * @extends Factory<Provider>
 */
final class ProviderFactory extends Factory
{
    protected $model = Provider::class;

    /** @return array<string, mixed> */
    #[Override]
    public function definition(): array
    {
        return [
            'code' => 'openai',
            'driver' => 'openai',
            'transport_kind' => 'direct_api',
            'base_url' => 'https://api.openai.com',
            'connection_config' => [
                'api_version' => 'v1',
                'wire_protocol' => 'responses',
            ],
            'is_active' => true,
        ];
    }
}
