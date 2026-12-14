<?php

namespace Phpactor\CodeTransform\Tests\Adapter\TolerantParser\Refactor;

use Generator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Phpactor\CodeTransform\Adapter\TolerantParser\Refactor\TolerantHereDoc;
use Phpactor\TextDocument\ByteOffset;
use Phpactor\TextDocument\TextDocumentBuilder;
use Phpactor\WorseReflection\Bridge\TolerantParser\AstProvider\TolerantAstProvider;

class TolerantHereDocTest extends TestCase
{
    #[DataProvider('provideStringToHereDoc')]
    #[DataProvider('provideHereDocToString')]
    public function testRefactor(string $string, string $expected): void
    {
        $source = '<?php $foo = ';
        $document = TextDocumentBuilder::create($source . $string . ';')->build();

        $edits = (new TolerantHereDoc(new TolerantAstProvider()))->refactor($document, ByteOffset::fromInt(strlen($source)));

        self::assertSame($source . $expected . ';', $edits->apply($document));
    }

    /**
     * @return Generator<string,array{string,string}>
     */
    public static function provideStringToHereDoc(): Generator
    {
        yield 'double quotes' => ['"foo $bar\n"', "<<<EOF\nfoo \$bar\\n\nEOF"];
        yield 'double quotes with escaped quotes' => ['"foo \"bar\""', "<<<EOF\nfoo \"bar\"\nEOF"];
        yield 'single quotes' => ['\'foo $bar\n\'', "<<<'EOF'\nfoo \$bar\\n\nEOF"];
        yield 'single quotes with escaped quotes' => ['\'foo \\\'bar\\\'\'', "<<<'EOF'\nfoo 'bar'\nEOF"];
        yield 'delimiter in the string' => ["\"foo\nEOF\"", "<<<EOF_\nfoo\nEOF\nEOF_"];
    }

    /**
     * @return Generator<string,array{string,string}>
     */
    public static function provideHereDocToString(): Generator
    {
        yield 'heredoc' => ["<<<EOF\nfoo \$bar\\n\nEOF", '"foo $bar\n"'];
        yield 'heredoc with quotes' => ["<<<EOF\nfoo \"{\$bar[\"baz\"]}\"\nEOF", '"foo \"{$bar["baz"]}\""'];
        yield 'heredoc with backslashes' => ["<<<EOF\nfoo \\\"bar\\\nEOF", '"foo \\\\\"bar\\\\"'];
        yield 'heredoc with indentation' => ["<<<EOF\n    foo\n      bar\n    EOF", "\"foo\n  bar\""];
        yield 'heredoc with spaces and new lines' => ["<<<EOF\n\n  foo \n\nEOF", "\"\n  foo \n\""];
        yield 'nowdoc' => ["<<<'EOF'\nfoo \$bar\\n 'baz'\nEOF", '\'foo $bar\\\\n \\\'baz\\\'\''];
    }
}
