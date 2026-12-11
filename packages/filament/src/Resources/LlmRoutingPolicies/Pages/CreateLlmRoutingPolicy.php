<?php

declare(strict_types=1);

namespace ControLlm\Filament\Resources\LlmRoutingPolicies\Pages;

use ControLlm\Filament\Resources\LlmRoutingPolicies\LlmRoutingPolicyResource;
use Filament\Resources\Pages\CreateRecord;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final class CreateLlmRoutingPolicy extends CreateRecord
{
    protected static string $resource = LlmRoutingPolicyResource::class;
}
