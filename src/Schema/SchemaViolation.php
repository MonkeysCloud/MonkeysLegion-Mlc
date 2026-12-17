<?php

declare(strict_types=1);

namespace MonkeysLegion\Mlc\Schema;

final readonly class SchemaViolation
{
    public function __construct(
        /** RFC 6901 JSON Pointer. The empty string identifies the root. */
        public string $path,
        public string $code,
        public string $message,
    ) {
    }

    public function __toString(): string
    {
        $location = $this->path === '' ? '(root)' : json_encode(
            $this->path,
            JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );

        return "{$location}: {$this->message}";
    }
}
