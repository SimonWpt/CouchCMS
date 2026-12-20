<?php

declare(strict_types=1);

namespace CouchCMS\Tests\Unit;

use CouchCMS\Domain\RichTextLineMode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RichTextLineModeTest extends TestCase
{
    public function testModeIsTakenFromTheClassParameter(): void
    {
        self::assertSame(RichTextLineMode::Paragraphs, RichTextLineMode::fromFieldClass(null));
        self::assertSame(RichTextLineMode::Paragraphs, RichTextLineMode::fromFieldClass(''));
        self::assertSame(RichTextLineMode::Paragraphs, RichTextLineMode::fromFieldClass('wide enter-brx'));
        self::assertSame(RichTextLineMode::LineBreaks, RichTextLineMode::fromFieldClass('enter-br'));
        self::assertSame(RichTextLineMode::LineBreaks, RichTextLineMode::fromFieldClass("  wide\tEnter-BR "));
        self::assertSame(RichTextLineMode::Paragraphs, RichTextLineMode::fromFieldClass('ck-enter-br'), 'the class of the CKEditor tweak has no effect');
        self::assertSame(RichTextLineMode::Paragraphs, RichTextLineMode::fromFieldClass('ck-enter-p ck-shiftenter-br'));
        self::assertSame(RichTextLineMode::SingleLine, RichTextLineMode::fromFieldClass('single-line'));
        self::assertSame(RichTextLineMode::SingleLine, RichTextLineMode::fromFieldClass('single-line enter-br'), 'the first one wins');

        self::assertFalse(RichTextLineMode::Paragraphs->isInline());
        self::assertTrue(RichTextLineMode::LineBreaks->isInline());
        self::assertTrue(RichTextLineMode::SingleLine->isInline());
    }

    public function testParagraphModeLeavesTheMarkupAlone(): void
    {
        $html = " <p>One</p>\n<p><br></p><h2>Two</h2> ";

        self::assertSame($html, RichTextLineMode::Paragraphs->apply($html));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function markup(): iterable
    {
        yield 'empty' => ['', '', ''];
        yield 'plain text' => ['Just text', 'Just text', 'Just text'];
        yield 'one paragraph' => ['<p>One <strong>bold</strong> word</p>', 'One <strong>bold</strong> word', 'One <strong>bold</strong> word'];
        yield 'two paragraphs' => ['<p>One</p><p>Two</p>', 'One<br>Two', 'One Two'];
        yield 'whitespace between paragraphs' => ["<p>One</p>\n  <p>Two</p>\n", 'One<br>Two', 'One Two'];
        yield 'empty line as written by Quill' => ['<p>One</p><p></p><p>Two</p>', 'One<br><br>Two', 'One Two'];
        yield 'empty line as written by CKEditor' => ['<p>One</p><p><br /></p><p>Two</p>', 'One<br><br>Two', 'One Two'];
        yield 'empty lines around the content' => ['<p></p><p>One</p><p><br></p><p></p>', 'One', 'One'];
        yield 'only empty lines' => ['<p><br></p><p></p>', '', ''];
        yield 'already inline' => ['One<br>Two <em>three</em>', 'One<br>Two <em>three</em>', 'One Two <em>three</em>'];
        yield 'attributes' => ['<p class="a" style="text-align: center;">One</p><P DIR=rtl>Two</P>', 'One<br>Two', 'One Two'];
        yield 'greater-than sign in an attribute' => ['<p title="a > b">One</p><p>Two</p>', 'One<br>Two', 'One Two'];
        yield 'headings and quotes' => ['<h1>Title</h1><blockquote><p>Quote</p></blockquote><p>Text</p>', 'Title<br>Quote<br>Text', 'Title Quote Text'];
        yield 'list' => ['<p>Fruit</p><ul><li>Apple</li><li>Pear</li></ul>', 'Fruit<br>Apple<br>Pear', 'Fruit Apple Pear'];
        yield 'inline tags starting like block tags' => ['<p><picture></picture><link-x>a</link-x><param>b</p>', '<picture></picture><link-x>a</link-x><param>b', '<picture></picture><link-x>a</link-x><param>b'];
        yield 'line break within a paragraph' => ["<p>One<br>\nTwo</p>", "One<br>\nTwo", 'One Two'];
        yield 'link over the whole line' => ['<p><a href="https://example.com/?a=1&amp;b=2">Link</a></p>', '<a href="https://example.com/?a=1&amp;b=2">Link</a>', '<a href="https://example.com/?a=1&amp;b=2">Link</a>'];
    }

    #[DataProvider('markup')]
    public function testBlocksBecomeLines(string $html, string $withBreaks, string $singleLine): void
    {
        self::assertSame($withBreaks, RichTextLineMode::LineBreaks->apply($html));
        self::assertSame($singleLine, RichTextLineMode::SingleLine->apply($html));

        // what has been converted once does not change any more
        self::assertSame($withBreaks, RichTextLineMode::LineBreaks->apply($withBreaks));
        self::assertSame($singleLine, RichTextLineMode::SingleLine->apply($singleLine));
    }

    public function testLinesAreJoinedInTheSpellingOfTheSanitizer(): void
    {
        self::assertSame('One<br />Two', RichTextLineMode::LineBreaks->apply('<p>One</p><p>Two</p>', '<br />'));
        self::assertSame('One<br />Two', RichTextLineMode::LineBreaks->apply('One<br />Two', '<br />'));
        self::assertSame('One Two', RichTextLineMode::SingleLine->apply('<p>One<br />Two</p>', '<br />'));
    }

    public function testControlCharactersUsedInternallyCannotForgeLines(): void
    {
        self::assertSame('OneTwo', RichTextLineMode::LineBreaks->apply("One\x03Two"));
        self::assertSame('AB<br>C', RichTextLineMode::LineBreaks->apply("<p>A\x01B</p><p>\x02C</p>"));
    }
}
