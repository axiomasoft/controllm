<?php

declare(strict_types=1);

namespace ControLlm\Errors;

use ControLlm\Contracts\Routing\PurposeAliasResolver;
use Override;
use Packman\Attributes\Api;
use Packman\Errors\Data\ErrorDescriptor;
use Packman\Errors\Enums\ErrorCategory;
use Packman\Errors\Exceptions\CodedException;

/**
 * Thrown when two active {@see PurposeAliasResolver} plugins
 * return conflicting canonical purposes for the same input and context.
 */
#[Api(since: '1.0')]
final class RoutingAliasConflict extends CodedException
{
    public function __construct(
        public readonly string $purpose,
        public readonly string $firstCanonical,
        public readonly string $conflictingCanonical,
    ) {
        parent::__construct(sprintf(
            'Conflicting PurposeAliasResolver results for "%s": "%s" vs "%s".',
            $purpose,
            $firstCanonical,
            $conflictingCanonical,
        ));
    }

    #[Override]
    public function errorDescriptor(): ErrorDescriptor
    {
        return new ErrorDescriptor(
            code: ControLlmErrorCode::RoutingAliasConflict,
            category: ErrorCategory::Internal,
            details: [
                'purpose' => $this->purpose,
                'first_canonical' => $this->firstCanonical,
                'conflicting_canonical' => $this->conflictingCanonical,
            ],
        );
    }
}
