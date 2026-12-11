<?php

declare(strict_types=1);

namespace ControLlm\Application\Validation;

use ControLlm\Application\Schema\CanonicalSchemaValidator;
use ControLlm\Domain\Dto\Requests\StructuredResult;
use ControLlm\Domain\Dto\Requests\StructuredTask;
use ControLlm\Domain\Enums\StructuredDisposition as Decision;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Packman\Attributes\Api;
use ReflectionClass;
use Throwable;
use TypeError;

/**
 * Parses and validates stored model JSON without sending, repairing, continuing, or scheduling paid calls.
 */
#[Api(since: '1.0')]
final readonly class StructuredTaskValidator
{
    public function __construct(
        private CanonicalSchemaValidator $schemas = new CanonicalSchemaValidator,
    ) {}

    /**
     * @template T of object
     *
     * @param  StructuredTask<T>  $task
     * @return StructuredResult<T>
     */
    public function validate(
        StructuredTask $task,
        string $raw,
        string $finishReason,
        bool $expectedNonempty = true,
        bool $unexpectedContent = false,
    ): StructuredResult {
        if ($finishReason === 'MAX_TOKENS') {
            return new StructuredResult(Decision::SplitRequired);
        }
        if (in_array($finishReason, ['SAFETY', 'REFUSAL'], true)) {
            return new StructuredResult(Decision::Refusal);
        }
        if ($unexpectedContent) {
            return new StructuredResult(Decision::Unsupported);
        }
        if ($finishReason !== 'STOP') {
            return new StructuredResult(Decision::Unsupported);
        }
        if ($raw === '' && $expectedNonempty) {
            return new StructuredResult(Decision::Incomplete);
        }
        $validation = $this->schemas->validate($raw, $task->schema);
        if ($validation->splitRequired) {
            return new StructuredResult(Decision::SplitRequired, errors: $validation->errors);
        }
        if (! $validation->valid()) {
            return new StructuredResult(Decision::InvalidSchema, errors: $validation->errors);
        }
        $decoded = json_decode($raw, associative: true, depth: 64, flags: JSON_THROW_ON_ERROR);
        if (! str_starts_with(ltrim($raw), '{') || ! is_array($decoded)) {
            return new StructuredResult(Decision::InvalidSchema, errors: ['object_required']);
        }
        try {
            $data = $this->hydrate($task->responseType, $decoded);
        } catch (Throwable $failure) {
            if ($failure instanceof ValidationException
                || $failure instanceof TypeError
                || $failure instanceof InvalidArgumentException
                || str_ends_with($failure::class, 'CannotCreateData')) {
                return new StructuredResult(Decision::InvalidSchema, errors: ['schema_hydration_failed']);
            }

            throw $failure;
        }
        $errors = $task->validator->errors($data);
        if (in_array('empty_required_output', $errors, true)) {
            return new StructuredResult(Decision::Incomplete, errors: $errors);
        }

        return $errors === []
            ? new StructuredResult(Decision::Accepted, $data)
            : new StructuredResult(Decision::InvalidSemantics, errors: $errors);
    }

    /**
     * @template T of object
     *
     * @param  class-string<T>  $class
     * @param  array<array-key, mixed>  $decoded
     * @return T
     */
    private function hydrate(string $class, array $decoded): object
    {
        if (method_exists($class, 'from')) {
            /** @var T $hydrated */
            $hydrated = $class::from($decoded);

            return $hydrated;
        }

        $reflection = new ReflectionClass($class);
        $constructor = $reflection->getConstructor();
        if ($constructor === null) {
            return $reflection->newInstance();
        }

        $args = [];
        foreach ($constructor->getParameters() as $param) {
            $name = $param->getName();
            if (array_key_exists($name, $decoded)) {
                $args[] = $decoded[$name];
            } elseif ($param->isDefaultValueAvailable()) {
                $args[] = $param->getDefaultValue();
            } else {
                throw new InvalidArgumentException("Missing required property '{$name}'.");
            }
        }

        return $reflection->newInstanceArgs($args);
    }
}
