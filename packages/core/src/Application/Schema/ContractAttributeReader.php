<?php

declare(strict_types=1);

namespace ControLlm\Application\Schema;

use ControLlm\Attributes\Description;
use Packman\Attributes\Api;
use ReflectionClass;
use ReflectionParameter;

/**
 * Reads `#[Description]` attributes from constructor parameters of a DTO contract.
 */
#[Api(since: '1.0')]
final readonly class ContractAttributeReader
{
    /**
     * @param  class-string  $class
     * @return array<string, string>
     */
    public function descriptions(string $class): array
    {
        $descriptions = [];

        foreach ($this->constructorParameters($class) as $parameter) {
            $attributes = $parameter->getAttributes(Description::class);

            if ($attributes === []) {
                continue;
            }

            $descriptions[$parameter->getName()] = $attributes[0]->newInstance()->text;
        }

        return $descriptions;
    }

    /**
     * @param  class-string  $class
     * @return list<ReflectionParameter>
     */
    private function constructorParameters(string $class): array
    {
        $constructor = (new ReflectionClass($class))->getConstructor();

        return $constructor === null ? [] : $constructor->getParameters();
    }
}
