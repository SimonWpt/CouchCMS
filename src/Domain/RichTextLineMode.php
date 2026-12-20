<?php

declare(strict_types=1);

namespace CouchCMS\Domain;

/**
 * How a richtext region treats lines.
 *
 * By default every line is a paragraph of its own (<p>). A region meant to be output inside an element
 * that cannot contain paragraphs (a heading, a link, a <span>) is switched with the 'class' parameter
 * of <cms:editable> to hold nothing but inline markup:
 *
 *   class='enter-br'     the Enter key starts a new line, the lines are saved joined by <br>
 *   class='single-line'  the content is one single line
 *
 * The class names of the "enterMode" tweak of the former CKEditor ('ck-enter-br' etc.) deliberately have no
 * effect: they are found in templates of sites that never had the tweak's listener installed, whose
 * content is therefore stored as paragraphs and must not be converted behind the editor's back.
 */
enum RichTextLineMode: string
{
    case Paragraphs = '';
    case LineBreaks = 'br';
    case SingleLine = 'single';

    /** Elements that form a line of their own. */
    private const string BLOCK_TAGS = 'address|article|aside|blockquote|dd|div|dl|dt|figcaption|figure|footer|h[1-6]|header|hr'
        . '|li|main|nav|ol|p|pre|section|table|tbody|td|tfoot|th|thead|tr|ul';

    /** The attributes of a tag: a '>' within a quoted value does not end the tag. */
    private const string ATTRIBUTES = '(?:[^>"\']|"[^"]*"|\'[^\']*\')*';

    private const string OPENED = "\x01";

    private const string CLOSED = "\x02";

    private const string BOUNDARY = "\x03";

    public static function fromFieldClass(?string $class): self
    {
        $names = preg_split('/\s+/', strtolower(trim((string) $class)), -1, PREG_SPLIT_NO_EMPTY);

        foreach ($names === false ? [] : $names as $name) {
            $mode = match ($name) {
                'enter-br' => self::LineBreaks,
                'single-line' => self::SingleLine,
                default => null,
            };

            if ($mode instanceof self) {
                return $mode;
            }
        }

        return self::Paragraphs;
    }

    public function isInline(): bool
    {
        return $this !== self::Paragraphs;
    }

    /**
     * Brings HTML into the form the mode stores: for the inline modes the block elements are removed
     * and what they contained becomes lines ("<p>One</p><p>Two</p>" => "One<br>Two" or "One Two").
     * Content that already has that form is returned as it is.
     *
     * @param string $lineBreak how the lines are joined: the spelling the caller's sanitizer uses ("<br>" or "<br />")
     */
    public function apply(string $html, string $lineBreak = '<br>'): string
    {
        if (!$this->isInline()) {
            return $html;
        }

        $html = str_replace([self::OPENED, self::CLOSED, self::BOUNDARY], '', $html);
        $html = self::replace('~<(?:' . self::BLOCK_TAGS . ')(?![\w:-])' . self::ATTRIBUTES . '>~i', self::OPENED, $html);
        $html = self::replace('~</(?:' . self::BLOCK_TAGS . ')\s*>~i', self::CLOSED, $html);

        // nested blocks ("<ul><li>", "</li></ul>") are one boundary, as is the end of a block followed by the next
        $html = self::replace('~\x01(?:\s*\x01)+~', self::OPENED, $html);
        $html = self::replace('~\x02(?:\s*\x02)+~', self::CLOSED, $html);
        $html = self::replace('~\x02\s*\x01|[\x01\x02]~', self::BOUNDARY, $html);

        $lines = [];
        foreach (explode(self::BOUNDARY, $html) as $line) {
            $line = trim($line);
            // an empty paragraph is often written as "<p><br></p>"
            $lines[] = preg_match('~^<br\s*/?>$~i', $line) === 1 ? '' : $line;
        }

        while ($lines !== [] && $lines[0] === '') {
            array_shift($lines);
        }
        while ($lines !== [] && $lines[count($lines) - 1] === '') {
            array_pop($lines);
        }

        if ($this === self::LineBreaks) {
            return implode($lineBreak, $lines);
        }

        $words = [];
        foreach ($lines as $line) {
            $line = trim(self::replace('~\s*(?:<br\s*/?>|[\r\n]+)\s*~i', ' ', $line));
            if ($line !== '') {
                $words[] = $line;
            }
        }

        return implode(' ', $words);
    }

    private static function replace(string $pattern, string $replacement, string $subject): string
    {
        return preg_replace($pattern, $replacement, $subject) ?? $subject;
    }
}
