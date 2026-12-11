<?php

declare(strict_types=1);

namespace ControLlm\Attributes;

use Attribute;
use Packman\Attributes\Api;

/**
 * Excludes a backend-only enum case from provider-facing structured-output schemas.
 */
#[Api(since: '1.0')]
#[Attribute(Attribute::TARGET_CLASS_CONSTANT)]
final class ExcludeFromProviderSchema {}
