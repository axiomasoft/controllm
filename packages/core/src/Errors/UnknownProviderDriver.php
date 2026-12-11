<?php

declare(strict_types=1);

namespace ControLlm\Errors;

use ControLlm\Application\Providers\ProviderDriverRegistry;
use Override;
use Packman\Attributes\Api;
use Packman\Errors\Data\ErrorDescriptor;
use Packman\Errors\Enums\ErrorCategory;
use Packman\Errors\Exceptions\CodedException;

/**
 * Thrown when a provider driver key cannot be resolved by {@see ProviderDriverRegistry}.
 */
#[Api(since: '1.0')]
final class UnknownProviderDriver extends CodedException
{
    public function __construct(public readonly string $driver)
    {
        parent::__construct("Unknown LLM provider driver: {$driver}.");
    }

    #[Override]
    public function errorDescriptor(): ErrorDescriptor
    {
        return new ErrorDescriptor(
            code: ControLlmErrorCode::UnknownProviderDriver,
            category: ErrorCategory::Validation,
            details: ['driver' => $this->driver],
        );
    }
}
