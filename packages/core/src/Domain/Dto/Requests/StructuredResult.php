<?php

declare(strict_types=1);

namespace ControLlm\Domain\Dto\Requests;

use ControLlm\Domain\Enums\StructuredDisposition;
use Packman\Attributes\Api;

/** @template-covariant T of object = never */
#[Api(since: '1.0')]
final readonly class StructuredResult
{
    /**
     * @param  T|null  $data
     * @param  list<string>  $errors
     */
    public function __construct(public StructuredDisposition $disposition, public ?object $data = null, public array $errors = []) {}
}
