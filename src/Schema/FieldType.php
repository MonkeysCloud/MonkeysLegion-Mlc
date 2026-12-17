<?php

declare(strict_types=1);

namespace MonkeysLegion\Mlc\Schema;

/** Supported configuration types, with their JSON Schema names. */
enum FieldType: string
{
    case String = 'string';
    case Integer = 'integer';
    case Number = 'number';
    case Boolean = 'boolean';
    case Object = 'object';
    case List = 'array';
}
