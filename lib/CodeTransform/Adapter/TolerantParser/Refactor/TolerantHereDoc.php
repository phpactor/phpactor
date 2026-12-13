<?php

declare(strict_types=1);

namespace Phpactor\CodeTransform\Adapter\TolerantParser\Refactor;

use Phpactor\WorseReflection\Core\AstProvider;
use Microsoft\PhpParser\Node\StringLiteral;
use Phpactor\CodeTransform\Domain\Refactor\ByteOffsetRefactor;
use Phpactor\TextDocument\ByteOffset;
use Phpactor\TextDocument\TextDocument;
use Phpactor\TextDocument\TextEdit;
use Phpactor\TextDocument\TextEdits;
use Microsoft\PhpParser\Token;
use Microsoft\PhpParser\MissingToken;
use Microsoft\PhpParser\TokenKind;

class TolerantHereDoc implements ByteOffsetRefactor
{
    public function __construct(private AstProvider $parser)
    {
    }

    public function refactor(TextDocument $document, ByteOffset $offset): TextEdits
    {
        $node = $this->parser
            ->get($document)
            ->getDescendantNodeAtPosition($offset->toInt())
        ;

        // If we're inside a variable inside a string literal, get the surrounding string
        if (!$node instanceof StringLiteral) {
            $node = $node->getFirstAncestor(StringLiteral::class);
        }

        if (!$node instanceof StringLiteral) {
            return TextEdits::none();
        }

        if ($node->startQuote instanceof Token && $node->startQuote->kind === TokenKind::HeredocStart) {
            if ($node->endQuote instanceof MissingToken) {
                return TextEdits::none();
            }
            return $this->convertFromHereDocToString($node);
        }

        return $this->convertFromStringToHereDoc($node);
    }

    private function convertFromStringToHereDoc(StringLiteral $node): TextEdits
    {
        $text = $node->getText();
        $quote = substr($text, 0, 1);
        $content = substr($text, 1, -1);

        if ($quote === '\'') {
            // variables and escape sequences have no meaning in a nowdoc either
            $content = strtr($content, ['\\\\' => '\\', '\\\'' => '\'']);
        } elseif ($quote === '"') {
            // an escaped quote would keep its backslash in a heredoc
            $content = (string)preg_replace_callback('{\\\\(.)}s', fn (array $m) => $m[1] === '"' ? '"' : $m[0], $content);
        } else {
            return TextEdits::none();
        }

        // the content is closed by the first line that begins with the delimiter
        $delimiter = 'EOF';
        while (preg_match('{^\h*' . $delimiter . '\b}m', $content)) {
            $delimiter .= '_';
        }

        return TextEdits::fromTextEdits([TextEdit::create(
            $node->getStartPosition(),
            $node->getEndPosition() - $node->getStartPosition(),
            '<<<' . ($quote === '\'' ? '\'' . $delimiter . '\'' : $delimiter) . PHP_EOL . $content . PHP_EOL . $delimiter
        )]);
    }

    private function convertFromHereDocToString(StringLiteral $node): TextEdits
    {
        $source = $node->getFileContents();
        $isNowdoc = str_contains((string)$node->startQuote?->getText($source), '\'');
        $delimiter = (string)$node->endQuote->getText($source);
        $indentation = substr($delimiter, 0, strspn($delimiter, " \t"));

        $children = is_array($node->children) ? $node->children : [];
        $content = '';
        foreach ($children as $index => $child) {
            $text = (string)$child->getFullText($source);

            if (!$child instanceof Token || $child->kind !== TokenKind::EncapsedAndWhitespace) {
                $content .= $text;
                continue;
            }

            $text = (string)preg_replace(($index === 0 ? '{(^|\R)' : '{(\R)') . $indentation . '}', '$1', $text);
            if ($index === array_key_last($children)) {
                // the last new line belongs to the delimiter
                $text = (string)preg_replace('{\R$}D', '', $text);
            }

            $content .= $isNowdoc ? addcslashes($text, '\\\'') : $this->escapeQuotes($text, $index === array_key_last($children));
        }

        $quote = $isNowdoc ? '\'' : '"';

        return TextEdits::fromTextEdits([TextEdit::create(
            $node->getStartPosition(),
            $node->getEndPosition() - $node->getStartPosition(),
            $quote . $content . $quote,
        )]);
    }

    /**
     * Escape the quotes, and a backslash in front of a quote or of the end of
     * the string if it is not escaped already.
     */
    private function escapeQuotes(string $text, bool $isEnd): string
    {
        return (string)preg_replace_callback(
            $isEnd ? '{(\\\\*)("|$)}D' : '{(\\\\*)(")}',
            fn (array $m) => $m[1] . (strlen($m[1]) % 2 ? '\\' : '') . ($m[2] ? '\\"' : ''),
            $text
        );
    }
}
