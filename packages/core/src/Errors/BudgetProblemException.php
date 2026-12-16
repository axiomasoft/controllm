<?php

declare(strict_types=1);

namespace ControLlm\Errors;

use Packman\Attributes\Api;
use RuntimeException;

/**
 * Domain problem exception for scoped budget wallet and privacy-tier enforcement.
 */
#[Api(since: '1.3')]
final class BudgetProblemException extends RuntimeException
{
    /** @return array{type: string, title: string, status: int, code: string} */
    public function problem(): array
    {
        $code = $this->getMessage();

        return [
            'type' => 'urn:packman:problem:controllm.'.strtolower($code),
            'title' => str_replace('_', ' ', $code),
            'status' => $this->getCode(),
            'code' => $code,
        ];
    }
}
