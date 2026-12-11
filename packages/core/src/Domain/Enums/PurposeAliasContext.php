<?php

declare(strict_types=1);

namespace ControLlm\Domain\Enums;

use Packman\Attributes\Api;

#[Api(since: '1.0')]
enum PurposeAliasContext: string
{
    case PolicyLookup = 'policy_lookup';
    case TargetSelection = 'target_selection';
}
