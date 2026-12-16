<?php

declare(strict_types=1);

namespace MonkeysLegion\Mlc\Tests\Unit\Validation;

use InvalidArgumentException;
use MonkeysLegion\Mlc\Exception\SchemaValidationException;
use MonkeysLegion\Mlc\Schema\ConfigSchema;
use MonkeysLegion\Mlc\Schema\Field;
use MonkeysLegion\Mlc\Schema\SchemaViolation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConfigSchemaTest extends TestCase
{
    public function testRequiredAndNullableAreIndependentAndModifiersDoNotMutate(): void
    {
        $base = Field::string();
        $schema = new ConfigSchema([
            'optional' => $base,
            'required' => $base->required(),
            'nullable' => $base->nullable()->required(),
        ]);

        self::assertSame([
            ['/required', 'required'],
            ['/nullable', 'required'],
        ], self::locations($schema, []));
        self::assertSame([
            ['/optional', 'type'],
            ['/required', 'type'],
        ], self::locations($schema, ['optional' => null, 'required' => null, 'nullable' => null]));
        self::assertSame([], $schema->validate(['required' => '', 'nullable' => null]));
        $schema->assertValid(['required' => 'ready', 'nullable' => 'ready']);
    }

    public function testStrictnessInheritsThroughListsAndCanBeOverridden(): void
    {
        $schema = new ConfigSchema([
            '_strict' => Field::boolean(),
            'nodes' => Field::listOf(Field::object([
                'name' => Field::string()->required(),
                'open' => Field::object([
                    'deep' => Field::object(['active' => Field::boolean()]),
                    'closed' => Field::object(strict: true),
                ], strict: false),
            ])),
        ], strict: true);

        self::assertSame([
            ['/nodes/0/name', 'required'],
            ['/nodes/0/open/deep/active', 'type'],
            ['/nodes/0/open/closed/x', 'unknown'],
            ['/nodes/0/a~1b~0c', 'unknown'],
            ['/extra', 'unknown'],
        ], self::locations($schema, [
            '_strict' => true,
            'nodes' => [[
                'a/b~c' => 'not logged',
                'open' => ['deep' => ['active' => 'true', 'x' => 1], 'closed' => ['x' => 2], 'x' => 3],
            ]],
            'extra' => 1,
        ]));
    }

    public function testDefaultPermissiveRootStillHonorsAnExplicitlyStrictChild(): void
    {
        $schema = new ConfigSchema(['child' => Field::object(strict: true)]);
        self::assertSame([['/child/x', 'unknown']], self::locations($schema, ['x' => true, 'child' => ['x' => true]]));
    }

    public function testTypesBoundsAndEnumDoNotCoerce(): void
    {
        $schema = new ConfigSchema([
            'port' => Field::integer(1, 65535),
            'weight' => Field::number(0.25, 2),
            'active' => Field::boolean(),
            'mode' => Field::string(['sync', 'async']),
            'label' => Field::string(),
        ]);

        self::assertSame([], $schema->validate(['port' => 65535, 'weight' => 2, 'active' => false, 'mode' => 'async']));
        self::assertSame([
            ['/port', 'type'], ['/weight', 'type'], ['/active', 'type'], ['/mode', 'enum'], ['/label', 'type'],
        ], self::locations($schema, ['port' => 1.0, 'weight' => INF, 'active' => 1, 'mode' => 'SYNC', 'label' => "\xff"]));
        self::assertSame([['/port', 'type'], ['/weight', 'type']], self::locations($schema, ['port' => '10', 'weight' => '1.2']));
        self::assertSame([['/port', 'minimum'], ['/weight', 'maximum']], self::locations($schema, ['port' => 0, 'weight' => 2.5]));
        self::assertSame([['/weight', 'type']], self::locations($schema, ['weight' => NAN]));
        self::assertSame([], $schema->validate(['port' => 1, 'weight' => 0.25]));
    }

    public function testContainersHaveDistinctShapesExceptForEmptyArrays(): void
    {
        $schema = new ConfigSchema(['objects' => Field::object(['name' => Field::string()]), 'items' => Field::listOf(Field::integer())]);
        self::assertSame([], $schema->validate(['objects' => [], 'items' => []]));
        self::assertSame([['', 'type']], self::locations($schema, [0 => 'not a map']));
        self::assertSame([['', 'type']], self::locations($schema, ["\xff" => 'invalid key']));
        self::assertSame([['/objects', 'type'], ['/items', 'type']], self::locations($schema, ['objects' => ['list'], 'items' => [1 => 5]]));
        self::assertSame([['/objects', 'type'], ['/items/1', 'type']], self::locations($schema, ['objects' => (object) [], 'items' => [1, false]]));
    }

    public function testAssertionReportsAllViolationsWithoutRejectedValues(): void
    {
        $schema = new ConfigSchema(['token' => Field::integer()->required()], strict: true);
        $data = ['token' => 'secret-value', "extra\n" => 'another-secret'];
        $errors = $schema->validate($data);
        self::assertSame(['"/token": Expected an integer.', '"/extra\n": Unknown field.'], $errors);

        try {
            $schema->assertValid($data);
            self::fail('Expected schema validation to throw.');
        } catch (SchemaValidationException $exception) {
            self::assertSame($errors, array_map(strval(...), $exception->violations));
            self::assertStringNotContainsString('secret', $exception->getMessage());
        }

        self::assertSame([], $schema->validate(['token' => 1]));
    }

    public function testJsonSchemaExportPreservesConstraintsAndUsesJsonObjects(): void
    {
        $schema = new ConfigSchema([
            'nodes' => Field::listOf(Field::object([
                'port' => Field::integer(1, 65535)->required(),
                'mode' => Field::string(['sync', 'async', 'sync'])->nullable()->describedAs('Worker mode'),
                'weight' => Field::number(min: 0.5),
                'enabled' => Field::boolean(),
                'metadata' => Field::object(strict: false),
            ])->nullable())->required(),
        ], strict: true, description: 'Settings');

        self::assertJsonStringEqualsJsonString(<<<'JSON'
        {
          "$schema": "https://json-schema.org/draft/2020-12/schema",
          "type": "object",
          "description": "Settings",
          "additionalProperties": false,
          "required": ["nodes"],
          "properties": {
            "nodes": {
              "type": "array",
              "items": {
                "type": ["object", "null"],
                "additionalProperties": false,
                "required": ["port"],
                "properties": {
                  "port": {"type": "integer", "minimum": 1, "maximum": 65535},
                  "mode": {"type": ["string", "null"], "enum": ["sync", "async", null], "description": "Worker mode"},
                  "weight": {"type": "number", "minimum": 0.5},
                  "enabled": {"type": "boolean"},
                  "metadata": {"type": "object", "properties": {}, "additionalProperties": true}
                }
              }
            }
          }
        }
        JSON, json_encode($schema->toJsonSchema(), JSON_THROW_ON_ERROR));

        $empty = (new ConfigSchema())->toJsonSchema();
        self::assertSame('{}', json_encode($empty['properties'], JSON_THROW_ON_ERROR));
        self::assertTrue($empty['additionalProperties']);
        self::assertArrayNotHasKey('required', $empty);
    }

    #[DataProvider('invalidDeclarations')]
    public function testInvalidDeclarationsFailEarly(callable $declare): void
    {
        $this->expectException(InvalidArgumentException::class);
        $declare();
    }

    public static function invalidDeclarations(): iterable
    {
        yield 'empty enum' => [static fn () => Field::string([])];
        yield 'associative enum' => [static fn () => Field::string(['key' => 'value'])];
        yield 'wrong enum type' => [static fn () => Field::string([true])];
        yield 'invalid enum UTF-8' => [static fn () => Field::string(["\xff"])];
        yield 'invalid description' => [static fn () => new ConfigSchema(description: "\xff")];
        yield 'integer field name' => [static fn () => new ConfigSchema([0 => Field::boolean()])];
        yield 'NUL-prefixed field name' => [static fn () => new ConfigSchema(["\0hidden" => Field::boolean()])];
        yield 'invalid field definition' => [static fn () => Field::object(['x' => 'string'])];
        yield 'reversed bounds' => [static fn () => Field::integer(2, 1)];
        yield 'infinite min' => [static fn () => Field::number(min: -INF)];
        yield 'NaN max' => [static fn () => Field::number(max: NAN)];
        yield 'required list item' => [static fn () => Field::listOf(Field::boolean()->required())];
    }

    private static function locations(ConfigSchema $schema, array $data): array
    {
        return array_map(
            static fn (SchemaViolation $violation): array => [$violation->path, $violation->code],
            $schema->violations($data),
        );
    }
}
