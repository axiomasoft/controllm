<?php

declare(strict_types=1);

namespace ControLlm\Filament\Resources\ExecutionTargets\Pages;

use ControLlm\Filament\Resources\ExecutionTargets\ExecutionTargetResource;
use Filament\Resources\Pages\ListRecords;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final class ListExecutionTargets extends ListRecords
{
    protected static string $resource = ExecutionTargetResource::class;
}
