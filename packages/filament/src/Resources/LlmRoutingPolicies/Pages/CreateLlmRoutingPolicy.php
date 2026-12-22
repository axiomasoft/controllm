<?php

declare(strict_types=1);

namespace ControLlm\Filament\Resources\LlmRoutingPolicies\Pages;

use ControLlm\Filament\Resources\LlmRoutingPolicies\LlmRoutingPolicyResource;
use ControLlm\Filament\Resources\LlmRoutingPolicies\Schemas\LlmRoutingPolicyForm;
use Filament\Resources\Pages\CreateRecord;
use Override;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final class CreateLlmRoutingPolicy extends CreateRecord
{
    protected static string $resource = LlmRoutingPolicyResource::class;

    #[Override]
    public function getTitle(): string
    {
        return __('controllm::controllm.titles.create_llm_routing_policy');
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    #[Override]
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return LlmRoutingPolicyForm::sanitizePayload($data);
    }
}
