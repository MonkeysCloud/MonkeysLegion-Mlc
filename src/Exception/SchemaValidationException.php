<?php

declare(strict_types=1);

namespace MonkeysLegion\Mlc\Exception;

use MonkeysLegion\Mlc\Schema\SchemaViolation;

final class SchemaValidationException extends ConfigException
{
    /** @param non-empty-list<SchemaViolation> $violations */
    public function __construct(public readonly array $violations)
    {
        parent::__construct('Configuration failed schema validation: ' . implode('; ', $violations));
    }
}
