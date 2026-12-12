<?php

declare(strict_types=1);

namespace ControLlm\Core\Tests\Unit;

use ControLlm\Application\Schema\CanonicalSchemaValidator;
use ControLlm\Application\Schema\JsonSchemaGenerator;
use ControLlm\Application\Schema\SchemaConstraints;
use ControLlm\Attributes\Description;
use ControLlm\Attributes\ExcludeFromProviderSchema;
use ControLlm\Domain\Dto\Schema\CanonicalSchema;
use InvalidArgumentException;
use RuntimeException;

enum SchemaFixtureUnit: string
{
    case Piece = 'pcs';
    case Meter = 'm';
    #[ExcludeFromProviderSchema]
    case Internal = 'internal';
}

final readonly class SchemaFixtureLine
{
    public function __construct(
        #[Description('Line title as printed in the document')]
        public string $title,
        #[SchemaConstraints(['minimum' => 0])]
        public float $quantity,
        public SchemaFixtureUnit $unit,
        public ?int $position = null,
    ) {}
}

final readonly class SchemaFixtureDocument
{
    /** @param list<SchemaFixtureLine> $lines */
    public function __construct(
        public array $lines,
        public ?SchemaFixtureLine $summary,
        #[SchemaConstraints(['enum' => ['draft', 'final'], 'maxLength' => 8])]
        public string $status,
        public bool $complete,
    ) {}
}

final readonly class SchemaFixtureUntypedList
{
    public function __construct(public array $items) {}
}

final readonly class SchemaFixtureUnion
{
    public function __construct(public int|string $value) {}
}

it('generates a deterministic provider schema from DTO constructors', function (): void {
    $schema = new JsonSchemaGenerator()->generate(SchemaFixtureDocument::class);
    $lineKey = str_replace('\\', '_', SchemaFixtureLine::class);

    expect(array_keys($schema))->toBe(['$defs', 'type', 'properties', 'required', 'additionalProperties'])
        ->and($schema['additionalProperties'])->toBeFalse()
        ->and($schema['required'])->toBe(['lines', 'status', 'complete'])
        ->and($schema['properties']['lines'])->toBe(['type' => 'array', 'items' => ['$ref' => '#/$defs/'.$lineKey]])
        ->and($schema['properties']['summary'])->toBe(['anyOf' => [['$ref' => '#/$defs/'.$lineKey], ['type' => 'null']]])
        ->and($schema['properties']['status'])->toBe(['type' => 'string', 'enum' => ['draft', 'final']])
        ->and($schema['$defs'][$lineKey]['properties'])->toBe([
            'title' => ['description' => 'Line title as printed in the document', 'type' => 'string'],
            'quantity' => ['type' => 'number'],
            'unit' => ['type' => 'string', 'enum' => ['pcs', 'm']],
            'position' => ['type' => ['integer', 'null']],
        ])
        ->and($schema['$defs'][$lineKey]['required'])->toBe(['title', 'quantity', 'unit']);
});

it('keeps every trusted constraint and nullable field in the canonical schema', function (): void {
    $schema = new JsonSchemaGenerator()->generate(SchemaFixtureDocument::class, canonical: true);
    $lineKey = str_replace('\\', '_', SchemaFixtureLine::class);

    expect($schema['required'])->toBe(['lines', 'summary', 'status', 'complete'])
        ->and($schema['properties']['status'])->toBe(['type' => 'string', 'enum' => ['draft', 'final'], 'maxLength' => 8])
        ->and($schema['$defs'][$lineKey]['properties']['quantity'])->toBe(['type' => 'number', 'minimum' => 0]);
});

it('refuses DTO shapes it cannot describe exactly', function (string $class, string $message): void {
    expect(fn (): array => new JsonSchemaGenerator()->generate($class))->toThrow(RuntimeException::class, $message);
})->with([
    'array without item type' => [SchemaFixtureUntypedList::class, 'Missing @param collection item type'],
    'union type' => [SchemaFixtureUnion::class, 'Unsupported union'],
]);

it('validates model output against the generated canonical schema', function (): void {
    $schema = new CanonicalSchema(new JsonSchemaGenerator()->generate(SchemaFixtureDocument::class, canonical: true));
    $validator = new CanonicalSchemaValidator;
    $valid = '{"lines":[{"title":"Cable","quantity":2.5,"unit":"m","position":null}],"summary":null,"status":"final","complete":true}';

    expect($validator->validate($valid, $schema)->errors)->toBe([])
        ->and($validator->validate('{"lines":[],"summary":null,"status":"final"}', $schema)->errors)->toBe(['schema:required'])
        ->and($validator->validate('{"lines":[{"title":"x","quantity":-1,"unit":"m","position":null}],"summary":null,"status":"final","complete":true}', $schema)->errors)->not->toBe([])
        ->and($validator->validate('{"lines":[{"title":"x","quantity":1,"unit":"internal","position":null}],"summary":null,"status":"final","complete":true}', $schema)->errors)->not->toBe([])
        ->and($validator->validate('{', $schema)->errors)->toBe(['invalid_json'])
        ->and($validator->validate($valid, $schema, 10)->splitRequired)->toBeTrue()
        ->and($validator->validateLocal($valid, $schema)->errors)->toBe([]);
});

it('only loads bounded, root-local schemas', function (array $definition): void {
    expect(fn () => new CanonicalSchemaValidator()->assertSchema(new CanonicalSchema($definition)))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'remote reference' => [['$ref' => 'https://example.test/schema.json']],
    'unknown local reference' => [['$ref' => '#/$defs/missing']],
    'recursive reference' => [['$defs' => ['node' => ['type' => 'object', 'properties' => ['next' => ['$ref' => '#/$defs/node']]]], '$ref' => '#/$defs/node']],
    'schema id' => [['$id' => 'https://example.test/x', 'type' => 'object']],
    'dynamic reference' => [['$dynamicRef' => '#node']],
    'too deep' => [array_reduce(range(1, 40), static fn (array $carry): array => ['type' => 'array', 'items' => $carry], ['type' => 'string'])],
]);
