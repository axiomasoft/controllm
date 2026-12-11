<?php

declare(strict_types=1);

namespace ControLlm\Database\Factories;

use ControLlm\Infrastructure\Eloquent\LlmCall;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Override;

/**
 * @extends Factory<LlmCall>
 */
final class LlmCallFactory extends Factory
{
    protected $model = LlmCall::class;

    /** @return array<string, mixed> */
    #[Override]
    public function definition(): array
    {
        return [
            'physical_call_id' => (string) Str::uuid7(),
            'logical_request_id' => (string) Str::uuid7(),
            'ordinal' => 1,
            'account_id' => 'default',
            'api_surface' => 'v1',
            'model' => 'gpt-6.1-terra',
            'request_epoch' => 1,
            'owner_attempt_id' => (string) Str::uuid7(),
            'owner_work_generation' => 1,
            'send_authorization_token' => (string) Str::uuid7(),
            'usage_status' => 'unknown',
            'cost_estimate' => '0.01000000',
            'receipt_id' => (string) Str::uuid7(),
            'receipt_state' => 'pending',
            'receipt_upload_key' => 'llm-receipts/v2/'.Str::uuid7().'.json.zst',
            'reservation_id' => (string) Str::uuid7(),
        ];
    }
}
