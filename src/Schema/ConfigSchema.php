<?php

declare(strict_types=1);

namespace MonkeysLegion\Mlc\Schema;

use MonkeysLegion\Mlc\Contracts\ConfigValidatorInterface;
use MonkeysLegion\Mlc\Exception\SchemaValidationException;

/** Standalone schema for an already-parsed configuration array. */
final readonly class ConfigSchema implements ConfigValidatorInterface
{
    private const string JSON_SCHEMA_DIALECT = 'https://json-schema.org/draft/2020-12/schema';

    private Field $root;

    /** @param array<string, Field> $fields */
    public function __construct(array $fields = [], bool $strict = false, ?string $description = null)
    {
        $root = Field::object($fields, $strict);
        $this->root = $description === null ? $root : $root->describedAs($description);
    }

    /**
     * @param array<array-key, mixed> $config
     * @return list<SchemaViolation>
     */
    public function violations(array $config): array
    {
        $violations = [];
        $this->root->collectViolations($config, '', false, $violations);

        return $violations;
    }

    /**
     * @param array<array-key, mixed> $config
     * @return list<string>
     */
    public function validate(array $config): array
    {
        return array_map(static fn (SchemaViolation $violation): string => (string) $violation, $this->violations($config));
    }

    /**
     * @param array<array-key, mixed> $config
     * @throws SchemaValidationException
     */
    public function assertValid(array $config): void
    {
        $violations = $this->violations($config);
        if ($violations !== []) {
            throw new SchemaValidationException($violations);
        }
    }

    /**
     * Returns a JSON Schema Draft 2020-12 document ready for json_encode().
     *
     * @return array<string, mixed>
     */
    public function toJsonSchema(): array
    {
        return ['$schema' => self::JSON_SCHEMA_DIALECT, ...$this->root->jsonSchemaKeywords(false)];
    }
}
