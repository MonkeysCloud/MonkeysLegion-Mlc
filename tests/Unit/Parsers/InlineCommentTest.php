<?php

declare(strict_types=1);

namespace MonkeysLegion\Mlc\Tests\Unit\Parsers;

use MonkeysLegion\Env\Contracts\EnvBootstrapperInterface;
use MonkeysLegion\Mlc\Parsers\MlcParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class InlineCommentTest extends TestCase
{
    #[DataProvider('values')]
    public function testOnlyRealCommentsAreRemoved(string $value, mixed $expected): void
    {
        $parser = new MlcParser($this->createStub(EnvBootstrapperInterface::class), __DIR__);

        self::assertSame(['key' => $expected, 'next' => 1], $parser->parseContent("key = {$value}\nnext = 1"));
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function values(): iterable
    {
        yield 'one line' => ['["#a", "b"]', ['#a', 'b']];
        yield 'single quotes' => ["['#a', 'b']", ['#a', 'b']];
        yield 'several lines' => ["[\n  \"#^/a$#D\", # first\n  '#b',\n  # a whole line\n  \"c\"\n]", ['#^/a$#D', '#b', 'c']];
        yield 'comment after the bracket' => ["[ # names\n  \"a\"\n]", ['a']];
        yield 'comment after a list' => ['["a"] # names', ['a']];
        yield 'escaped quote' => ['["a \"#1\"", "b"] # c', ['a "#1"', 'b']];
        yield 'quoted text' => ['"a # b"', 'a # b'];
        yield 'number' => ['1800 # 30 minutes', 1800];
        yield 'apostrophe' => ["Don't panic # it's fine", "Don't panic"];
        yield 'unclosed quote' => ["'tis # a comment", "'tis"];
    }
}
