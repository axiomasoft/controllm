<?php

declare(strict_types=1);

namespace ControLlm\Database\Factories;

use ControLlm\Infrastructure\Eloquent\LlmAccount;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Override;

/**
 * @extends Factory<LlmAccount>
 */
final class LlmAccountFactory extends Factory
{
    protected $model = LlmAccount::class;

    /** @return array<string, mixed> */
    #[Override]
    public function definition(): array
    {
        return [
            'id' => (string) Str::uuid7(),
            'execution_via' => 'direct_api',
            'label' => 'account-'.Str::lower(Str::random(8)),
            'credential_key' => 'openai_default',
            'budget_account_id' => 'budget-'.Str::lower(Str::random(8)),
            'billing_mode' => 'metered_api',
            'billing_tier' => 'paid_standard',
            'status' => 'active',
            'max_concurrency' => 4,
            'active_inflight' => 0,
            'is_available_remote' => true,
            'locally_enabled' => true,
        ];
    }
}
