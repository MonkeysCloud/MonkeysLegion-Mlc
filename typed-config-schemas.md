# Typed configuration schemas

`MonkeysLegion\Mlc\Schema\ConfigSchema` validates an already-parsed PHP configuration array. It is independent of the parser, loader, framework boot, and CLI. Applications must call it explicitly; this change does not wire it into those entry points or replace the existing `Validator\SchemaValidator`.

```php
use MonkeysLegion\Mlc\Schema\ConfigSchema;
use MonkeysLegion\Mlc\Schema\Field;

$schema = new ConfigSchema([
    'database' => Field::object([
        'host' => Field::string()->required(),
        'port' => Field::integer(min: 1, max: 65535)->required(),
        'tls' => Field::boolean(),
    ])->required(),
    'workers' => Field::listOf(Field::object([
        'mode' => Field::string(['sync', 'async'])->required(),
        'weight' => Field::number(min: 0)->nullable(),
    ])),
    'metadata' => Field::object(strict: false),
], strict: true, description: 'Application settings');

// Pass the parsed values (for example, $config->all() for base values only).
$schema->assertValid([
    'database' => ['host' => 'localhost', 'port' => 5432],
    'workers' => [['mode' => 'async', 'weight' => null]],
    'metadata' => ['owner' => 'operations'],
]);
```

## Validation rules

- Fields are optional unless marked `required()`. A missing field is different from an explicit `null`: `nullable()` permits `null` but does not make a required field optional. No defaults are applied and no data is mutated or coerced. `required()`, `nullable()`, and `describedAs()` return new field definitions.
- `string()` accepts UTF-8 strings and can restrict values to a non-empty, case-sensitive list. `integer()` accepts PHP `int` values; `number()` accepts integers and finite floats. Both support inclusive bounds. `boolean()` accepts only `true` or `false`.
- `object()` accepts PHP arrays with UTF-8 string keys; keys that PHP converts to integers are unsupported. `listOf()` accepts zero-indexed sequential arrays and validates each item. Empty PHP arrays are accepted in either position because PHP cannot distinguish an empty map from an empty list.
- Unknown fields are allowed by default. `new ConfigSchema(..., strict: true)` rejects unknown fields at the root and in nested objects, including objects inside lists. `Field::object(..., strict: false)` opts that object and its subtree out unless a descendant explicitly opts back in. Known fields are still checked in permissive objects. Declared names are literal, so `_strict` is not reserved. Names starting with NUL cannot be declared because PHP omits them when encoding JSON object properties.
- Invalid declarations (for example, reversed bounds or a non-`Field` child) throw `InvalidArgumentException` at construction. Validation failures are separate from declaration errors.

`violations($data)` returns all violations as objects with `path` (an RFC 6901 JSON Pointer), `code` (`required`, `unknown`, `type`, `enum`, `minimum`, or `maximum`), and `message`. For example, a wrong `mode` in the first worker has path `/workers/0/mode`; an empty path identifies the root. Invalid containers produce a single type error rather than errors for every child. `validate($data)` implements `ConfigValidatorInterface` and returns those errors as strings. `assertValid($data)` throws `SchemaValidationException` with the violations when validation fails. Diagnostics do not print rejected values.

## JSON Schema export

```php
$json = json_encode(
    $schema->toJsonSchema(),
    JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
);
```

The result is a JSON Schema Draft 2020-12 document for editor tooling or external validators. It includes property and item schemas, required names, nullability, allowed strings, numeric bounds, descriptions, and the effective `additionalProperties` policy of each object. It exports only the declaration, not the configuration values.

JSON Schema applies JSON semantics: send `{}` for an empty object and `[]` for an empty list. Its `integer` type also permits numbers with no fractional part such as `1.0`, whereas PHP validation requires an actual `int`.
