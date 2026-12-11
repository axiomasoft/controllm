<?php

declare(strict_types=1);

namespace ControLlm\Application\Schema;

use BackedEnum;
use ControLlm\Attributes\ExcludeFromProviderSchema;
use Packman\Attributes\Api;
use ReflectionClass;
use ReflectionEnum;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use RuntimeException;
use UnitEnum;

/**
 * Reflection mapper from DTO classes to deterministic JSON Schema for structured outputs.
 */
#[Api(since: '1.0')]
final readonly class JsonSchemaGenerator
{
    public function __construct(
        private DataTypeGraph $types = new DataTypeGraph,
        private ContractAttributeReader $descriptions = new ContractAttributeReader,
    ) {}

    /**
     * @param  class-string<object>  $class
     * @return array<string, mixed>
     */
    public function generate(string $class, bool $canonical = false): array
    {
        $defs = [];
        $root = $this->classSchema($class, $defs, $canonical);

        if ($defs === []) {
            return $root;
        }

        ksort($defs);

        return ['$defs' => $defs, ...$root];
    }

    /**
     * @param  class-string<object>  $class
     * @param  array<string, array<string, mixed>>  $defs
     * @return array<string, mixed>
     */
    private function classSchema(string $class, array &$defs, bool $canonical): array
    {
        $reflection = new ReflectionClass($class);
        $constructor = $reflection->getConstructor();

        if ($constructor === null) {
            throw new RuntimeException("Data class {$class} must define a constructor.");
        }

        $descriptions = $this->descriptions->descriptions($class);

        $properties = [];
        $required = [];

        foreach ($constructor->getParameters() as $parameter) {
            $name = $parameter->getName();
            $schema = $this->parameterSchema($parameter, $constructor, $defs, $canonical);

            foreach ($parameter->getAttributes(SchemaConstraints::class) as $attribute) {
                $keywords = $attribute->newInstance()->keywords;

                if ($canonical) {
                    $schema = [...$schema, ...$keywords];
                } elseif (array_key_exists('enum', $keywords)) {
                    $schema = [...$schema, 'enum' => $keywords['enum']];
                }
            }

            $properties[$name] = isset($descriptions[$name])
                ? ['description' => $descriptions[$name], ...$schema]
                : $schema;

            if (! $parameter->isDefaultValueAvailable() && ($canonical || ! $this->allowsNull($parameter))) {
                $required[] = $name;
            }
        }

        return [
            'type' => 'object',
            'properties' => $properties,
            'required' => $required,
            'additionalProperties' => false,
        ];
    }

    /**
     * @param  array<string, array<string, mixed>>  $defs
     * @return array<string, mixed>
     */
    private function parameterSchema(ReflectionParameter $parameter, ReflectionMethod $constructor, array &$defs, bool $canonical): array
    {
        $type = $parameter->getType();

        if (! $type instanceof ReflectionNamedType) {
            throw new RuntimeException("Unsupported union/intersection type on parameter \${$parameter->getName()}.");
        }

        if ($type->getName() === 'array') {
            $schema = $this->arraySchema($parameter, $constructor, $defs, $canonical);

            return $this->allowsNull($parameter) ? $this->withNull($schema) : $schema;
        }

        $schema = $this->namedTypeSchema($type->getName(), $constructor->getDeclaringClass(), $defs, $canonical);

        return $this->allowsNull($parameter) ? $this->withNull($schema) : $schema;
    }

    /**
     * @param  ReflectionClass<object>  $context
     * @param  array<string, array<string, mixed>>  $defs
     * @return array<string, mixed>
     */
    private function namedTypeSchema(string $typeName, ReflectionClass $context, array &$defs, bool $canonical): array
    {
        return match (true) {
            $typeName === 'string' => ['type' => 'string'],
            $typeName === 'int' => ['type' => 'integer'],
            $typeName === 'float' => ['type' => 'number'],
            $typeName === 'bool' => ['type' => 'boolean'],
            $this->types->isEnum($typeName) && is_subclass_of($typeName, BackedEnum::class) => $this->enumSchema($typeName),
            $this->types->isDataClass($typeName) => $this->dataClassRef($typeName, $defs, $canonical),
            default => throw new RuntimeException("Unsupported schema type {$typeName} in {$context->getName()}."),
        };
    }

    /**
     * @param  class-string<UnitEnum&BackedEnum>  $enum
     * @return array<string, mixed>
     */
    private function enumSchema(string $enum): array
    {
        $reflection = new ReflectionEnum($enum);
        $backingType = $reflection->getBackingType();
        $schemaType = $backingType instanceof ReflectionNamedType && $backingType->getName() === 'int'
            ? 'integer'
            : 'string';

        $values = [];

        foreach ($reflection->getCases() as $case) {
            if ($case->getAttributes(ExcludeFromProviderSchema::class) !== []) {
                continue;
            }

            $values[] = $case->getBackingValue();
        }

        return ['type' => $schemaType, 'enum' => $values];
    }

    /**
     * @param  class-string<object>  $class
     * @param  array<string, array<string, mixed>>  $defs
     * @return array<string, mixed>
     */
    private function dataClassRef(string $class, array &$defs, bool $canonical): array
    {
        $key = str_replace('\\', '_', ltrim($class, '\\'));

        if (! isset($defs[$key])) {
            $defs[$key] = ['type' => 'object', 'properties' => [], 'required' => [], 'additionalProperties' => false];
            $defs[$key] = $this->classSchema($class, $defs, $canonical);
        }

        return ['$ref' => "#/\$defs/{$key}"];
    }

    /**
     * @param  array<string, array<string, mixed>>  $defs
     * @return array<string, mixed>
     */
    private function arraySchema(ReflectionParameter $parameter, ReflectionMethod $constructor, array &$defs, bool $canonical): array
    {
        $itemType = $this->types->docblockArrayItemType($parameter, $constructor);

        if ($itemType === null) {
            throw new RuntimeException("Missing @param collection item type for \${$parameter->getName()}.");
        }

        return [
            'type' => 'array',
            'items' => $this->namedTypeSchema($itemType, $constructor->getDeclaringClass(), $defs, $canonical),
        ];
    }

    private function allowsNull(ReflectionParameter $parameter): bool
    {
        $type = $parameter->getType();

        return $type instanceof ReflectionNamedType && $type->allowsNull();
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    private function withNull(array $schema): array
    {
        if (isset($schema['$ref']) || isset($schema['enum'])) {
            return ['anyOf' => [$schema, ['type' => 'null']]];
        }

        $schema['type'] = [$schema['type'], 'null'];

        return $schema;
    }
}
