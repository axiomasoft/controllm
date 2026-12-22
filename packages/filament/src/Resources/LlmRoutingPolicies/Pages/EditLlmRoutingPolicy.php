<?php

declare(strict_types=1);

namespace ControLlm\Filament\Resources\LlmRoutingPolicies\Pages;

use ControLlm\Filament\Resources\LlmRoutingPolicies\LlmRoutingPolicyResource;
use ControLlm\Filament\Resources\LlmRoutingPolicies\Schemas\LlmRoutingPolicyForm;
use ControLlm\Infrastructure\Eloquent\LlmRoutingPolicy;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;
use Override;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final class EditLlmRoutingPolicy extends EditRecord
{
    protected static string $resource = LlmRoutingPolicyResource::class;

    #[Override]
    public function getTitle(): string
    {
        return __('controllm::controllm.titles.edit_llm_routing_policy');
    }

    #[Override]
    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
            DeleteAction::make(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    #[Override]
    protected function mutateFormDataBeforeSave(array $data): array
    {
        $policy = $this->getRecord();
        if ($policy instanceof LlmRoutingPolicy) {
            $submitted = is_array($data['criteria'] ?? null) ? $data['criteria'] : [];
            $data['criteria'] = array_replace($policy->criteria, $submitted);
        }

        return LlmRoutingPolicyForm::sanitizePayload($data);
    }
}
