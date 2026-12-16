<?php

declare(strict_types=1);

namespace MonkeysLegion\Mlc\Schema;

use InvalidArgumentException;

/** Immutable definition of a configuration value. */
final class Field
{
    /** @var array<string, self> */
    private array $fields = [];

    /** @var non-empty-list<string>|null */
    private ?array $allowed = null;

    private bool $required = false;
    private bool $nullable = false;
    private ?string $description = null;

    private function __construct(
        private readonly FieldType $type,
        private readonly ?bool $strict = null,
        private readonly ?self $items = null,
        private readonly int|float|null $min = null,
        private readonly int|float|null $max = null,
    ) {
        if (self::isNonFinite($min) || self::isNonFinite($max) || ($min !== null && $max !== null && $min > $max)) {
            throw new InvalidArgumentException('Numeric bounds must be finite and the minimum cannot exceed the maximum.');
        }
    }

    /** @param list<string>|null $allowed Non-empty, exact, case-sensitive allowed values, or null for any string. */
    public static function string(?array $allowed = null): self
    {
        $field = new self(FieldType::String);
        if ($allowed === null) {
            return $field;
        }

        if ($allowed === [] || !array_is_list($allowed)) {
            throw new InvalidArgumentException('Allowed values must be a non-empty list of strings.');
        }

        $values = [];
        foreach ($allowed as $value) {
            if (!self::isUtf8String($value)) {
                throw new InvalidArgumentException('Allowed values must be valid UTF-8 strings.');
            }
            $values[] = $value;
        }
        $field->allowed = array_values(array_unique($values, SORT_STRING));

        return $field;
    }

    public static function integer(?int $min = null, ?int $max = null): self
    {
        return new self(FieldType::Integer, min: $min, max: $max);
    }

    /** Accepts PHP integers and finite floats. */
    public static function number(int|float|null $min = null, int|float|null $max = null): self
    {
        return new self(FieldType::Number, min: $min, max: $max);
    }

    public static function boolean(): self
    {
        return new self(FieldType::Boolean);
    }

    /** @param array<string, self> $fields Use null strictness to inherit the enclosing object's policy. */
    public static function object(array $fields = [], ?bool $strict = null): self
    {
        $field = new self(FieldType::Object, strict: $strict);
        foreach ($fields as $name => $definition) {
            if (!self::isUtf8String($name) || !$definition instanceof self) {
                throw new InvalidArgumentException('Object members must map UTF-8 string names to Field definitions.');
            }
            if (str_starts_with($name, "\0")) {
                throw new InvalidArgumentException('Object member names cannot start with NUL.');
            }
            $field->fields[$name] = $definition;
        }

        return $field;
    }

    public static function listOf(self $items): self
    {
        if ($items->required) {
            throw new InvalidArgumentException('Required is only meaningful for object members, not list items.');
        }

        return new self(FieldType::List, items: $items);
    }

    public function required(): self
    {
        $field = clone $this;
        $field->required = true;

        return $field;
    }

    public function nullable(): self
    {
        $field = clone $this;
        $field->nullable = true;

        return $field;
    }

    public function describedAs(string $description): self
    {
        if (!self::isUtf8String($description)) {
            throw new InvalidArgumentException('Field descriptions must be valid UTF-8.');
        }

        $field = clone $this;
        $field->description = $description;

        return $field;
    }

    /**
     * @internal Use ConfigSchema to validate configuration.
     * @param list<SchemaViolation> $violations
     */
    public function collectViolations(mixed $value, string $path, bool $strict, array &$violations): void
    {
        if ($value === null && $this->nullable) {
            return;
        }

        switch ($this->type) {
            case FieldType::Object:
                if (!is_array($value) || !self::hasObjectKeys($value)) {
                    $this->addTypeViolation($path, $violations);
                    return;
                }
                $strict = $this->strict ?? $strict;
                foreach ($this->fields as $key => $field) {
                    $childPath = self::childPath($path, $key);
                    if (array_key_exists($key, $value)) {
                        $field->collectViolations($value[$key], $childPath, $strict, $violations);
                    } elseif ($field->required) {
                        $violations[] = new SchemaViolation($childPath, 'required', 'Required field is missing.');
                    }
                }
                if ($strict) {
                    foreach ($value as $key => $_) {
                        if (!isset($this->fields[$key])) {
                            $violations[] = new SchemaViolation(self::childPath($path, $key), 'unknown', 'Unknown field.');
                        }
                    }
                }
                return;
            case FieldType::List:
                if (!is_array($value) || !array_is_list($value)) {
                    $this->addTypeViolation($path, $violations);
                    return;
                }
                foreach ($value as $index => $item) {
                    $this->items?->collectViolations($item, self::childPath($path, (string) $index), $strict, $violations);
                }
                return;
            case FieldType::String:
                if (!self::isUtf8String($value)) {
                    $this->addTypeViolation($path, $violations);
                } elseif ($this->allowed !== null && !in_array($value, $this->allowed, true)) {
                    $violations[] = new SchemaViolation($path, 'enum', 'Value is not in the allowed set.');
                }
                return;
            case FieldType::Integer:
            case FieldType::Number:
                if (!is_int($value) && ($this->type === FieldType::Integer || !is_float($value) || !is_finite($value))) {
                    $this->addTypeViolation($path, $violations);
                    return;
                }
                if ($this->min !== null && $value < $this->min) {
                    $violations[] = new SchemaViolation($path, 'minimum', "Value must be at least {$this->min}.");
                }
                if ($this->max !== null && $value > $this->max) {
                    $violations[] = new SchemaViolation($path, 'maximum', "Value must be at most {$this->max}.");
                }
                return;
            case FieldType::Boolean:
                if (!is_bool($value)) {
                    $this->addTypeViolation($path, $violations);
                }
        }
    }

    /**
     * @internal Use ConfigSchema to export a schema document.
     * @return array<string, mixed>
     */
    public function jsonSchemaKeywords(bool $strict): array
    {
        $schema = ['type' => $this->nullable ? [$this->type->value, 'null'] : $this->type->value];
        if ($this->description !== null) {
            $schema['description'] = $this->description;
        }
        if ($this->allowed !== null) {
            $schema['enum'] = $this->nullable ? [...$this->allowed, null] : $this->allowed;
        }
        if ($this->min !== null) {
            $schema['minimum'] = $this->min;
        }
        if ($this->max !== null) {
            $schema['maximum'] = $this->max;
        }
        if ($this->type === FieldType::Object) {
            $strict = $this->strict ?? $strict;
            $properties = [];
            $required = [];
            foreach ($this->fields as $key => $field) {
                $properties[$key] = $field->jsonSchemaKeywords($strict);
                if ($field->required) {
                    $required[] = $key;
                }
            }
            $schema['properties'] = (object) $properties;
            $schema['additionalProperties'] = !$strict;
            if ($required !== []) {
                $schema['required'] = $required;
            }
        }
        if ($this->items !== null) {
            $schema['items'] = $this->items->jsonSchemaKeywords($strict);
        }

        return $schema;
    }

    /** @param list<SchemaViolation> $violations */
    private function addTypeViolation(string $path, array &$violations): void
    {
        $expected = match ($this->type) {
            FieldType::String => 'a UTF-8 string',
            FieldType::Integer => 'an integer',
            FieldType::Number => 'a finite number',
            FieldType::Boolean => 'a boolean',
            FieldType::Object => 'an object (an array with string keys)',
            FieldType::List => 'a list (a zero-indexed sequential array)',
        };
        $null = $this->nullable ? ' or null' : '';
        $violations[] = new SchemaViolation($path, 'type', "Expected {$expected}{$null}.");
    }

    private static function childPath(string $parent, string $key): string
    {
        return $parent . '/' . str_replace(['~', '/'], ['~0', '~1'], $key);
    }

    /**
     * @param array<array-key, mixed> $value
     * @phpstan-assert-if-true array<string, mixed> $value
     */
    private static function hasObjectKeys(array $value): bool
    {
        foreach ($value as $key => $_) {
            if (!self::isUtf8String($key)) {
                return false;
            }
        }

        return true;
    }

    /** @phpstan-assert-if-true string $value */
    private static function isUtf8String(mixed $value): bool
    {
        return is_string($value) && preg_match('//u', $value) === 1;
    }

    private static function isNonFinite(int|float|null $value): bool
    {
        return is_float($value) && !is_finite($value);
    }
}
