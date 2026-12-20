<?php

declare(strict_types=1);

namespace CouchCMS\Security;

use NoDiscard;

/**
 * Rebuilds the attributes of an HTML tag that came from a visitor (query string, front-end form,
 * comment) from a list of known-harmless ones.
 *
 * The legacy filter looked for dangerous words in the attribute string and passed everything
 * else on as it was. Event handlers it did not know (`onbeforetoggle`, ...) got through, and a
 * value holding an encoded `">` closed the tag and opened another one of the visitor's choice
 * (`<iframe>`, `<base>`). Here nothing is passed on: each attribute is parsed, kept only when
 * it is on the list, and written out again quoted and escaped.
 */
final class AttributeSanitizer
{
    /** Attributes that are harmless on every element. */
    private const GLOBAL_ATTRIBUTES = ['class', 'id', 'title', 'lang', 'dir', 'align', 'style'];

    /** @var array<string, list<string>> */
    private const TAG_ATTRIBUTES = [
        'a' => ['href', 'target', 'rel', 'hreflang', 'name'],
        'img' => ['src', 'alt', 'width', 'height', 'border'],
        'blockquote' => ['cite'],
        'del' => ['cite', 'datetime'],
        'ins' => ['cite', 'datetime'],
        'time' => ['datetime'],
        'ol' => ['start', 'type', 'reversed'],
        'ul' => ['type'],
        'li' => ['value', 'data-list'], // data-list: list type written by the Quill editor
        'pre' => ['spellcheck', 'data-language'],
        'div' => ['data-language'],
        'font' => ['color', 'size', 'face'],
        'details' => ['open'],
        'hr' => ['width', 'size', 'noshade'],
        'table' => ['width', 'height', 'border', 'cellpadding', 'cellspacing', 'summary'],
        'col' => ['span', 'width', 'valign'],
        'colgroup' => ['span', 'width', 'valign'],
        'thead' => ['valign'],
        'tbody' => ['valign'],
        'tfoot' => ['valign'],
        'tr' => ['valign'],
        'td' => ['colspan', 'rowspan', 'headers', 'width', 'height', 'valign', 'abbr', 'bgcolor', 'data-row'],
        'th' => ['colspan', 'rowspan', 'headers', 'width', 'height', 'valign', 'abbr', 'bgcolor', 'data-row', 'scope'],
    ];

    /**
     * CSS properties of plain text formatting. Nothing that takes an element out of the flow
     * (`position`), stacks it (`z-index`), fires events (`content-visibility`, `animation`) or
     * loads something.
     */
    private const STYLE_PROPERTIES = [
        'color', 'background', 'background-color',
        'font', 'font-family', 'font-size', 'font-style', 'font-weight', 'font-variant',
        'line-height', 'letter-spacing', 'word-spacing',
        'text-align', 'text-decoration', 'text-indent', 'text-transform', 'vertical-align', 'white-space',
        'width', 'height', 'min-width', 'max-width', 'min-height', 'max-height',
        'margin', 'margin-top', 'margin-right', 'margin-bottom', 'margin-left',
        'padding', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left',
        'border', 'border-top', 'border-right', 'border-bottom', 'border-left',
        'border-width', 'border-style', 'border-color', 'border-collapse', 'border-spacing', 'border-radius',
        'float', 'clear', 'display', 'direction',
        'list-style', 'list-style-type', 'list-style-position', 'caption-side', 'table-layout',
    ];

    private const URL_ATTRIBUTES = ['href', 'src', 'cite'];

    private const URL_SCHEMES = ['http', 'https', 'mailto', 'tel'];

    /**
     * @param string $tagName       name of the element, any case
     * @param string $rawAttributes everything between the tag name and the closing `>`
     *
     * @return string the kept attributes, e.g. `href="/a?b=1&amp;c=2" title="x"` (no leading space)
     */
    #[NoDiscard]
    public function sanitize(string $tagName, string $rawAttributes, string $charset = 'UTF-8'): string
    {
        $tagName = strtolower($tagName);
        $allowed = [...self::GLOBAL_ATTRIBUTES, ...(self::TAG_ATTRIBUTES[$tagName] ?? [])];
        $kept = [];

        foreach ($this->parse($rawAttributes) as [$name, $rawValue]) {
            if (!in_array($name, $allowed, true) || isset($kept[$name])) {
                continue; // browsers use the first of two attributes of the same name
            }

            $value = $rawValue === null ? '' : $this->decode($rawValue, $charset);
            if (in_array($name, self::URL_ATTRIBUTES, true) && !$this->isHarmlessUrl($value)) {
                continue;
            }
            if ($name === 'style') {
                $value = $this->sanitizeStyle($value);
                if ($value === '') {
                    continue;
                }
            }

            $kept[$name] = $name . '="' . $this->encode($value, $charset) . '"';
        }

        return implode(' ', $kept);
    }

    /**
     * @return list<array{string, string|null}> lower-cased name and the value as written (null: none)
     */
    private function parse(string $rawAttributes): array
    {
        $pattern = '~([a-z_:][-a-z0-9_:.]*)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'=<>`]+)))?~i';
        if (preg_match_all($pattern, $rawAttributes, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL) === false) {
            return [];
        }

        $attributes = [];
        foreach ($matches as $match) {
            $attributes[] = [strtolower((string) $match[1]), $match[2] ?? $match[3] ?? $match[4] ?? null];
        }

        return $attributes;
    }

    /** The value as a browser reads it: character references resolved once. */
    private function decode(string $value, string $charset): string
    {
        $decoded = @html_entity_decode($value, ENT_QUOTES | ENT_HTML5, $charset);

        return str_replace("\0", '', $decoded);
    }

    private function encode(string $value, string $charset): string
    {
        $encoded = @htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, $charset);

        return $encoded !== '' || $value === '' ? $encoded : htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Keeps the declarations of known formatting properties whose value is made of plain words,
     * numbers and colours: no `url()`, no `expression()`, no escapes, no comments.
     */
    private function sanitizeStyle(string $style): string
    {
        $kept = [];
        foreach (explode(';', $style) as $declaration) {
            $parts = explode(':', $declaration, 2);
            if (count($parts) !== 2) {
                continue;
            }

            $property = strtolower(trim($parts[0]));
            $value = trim($parts[1]);
            if ($value === '' || !in_array($property, self::STYLE_PROPERTIES, true)) {
                continue;
            }

            // colour functions are the only ones allowed: take them out, then no bracket may be left
            $plain = (string) preg_replace('/\b(?:rgb|rgba|hsl|hsla)\(\s*[0-9.,%\s\/]+\)/i', 'c', $value);
            if (preg_match('/^[a-z0-9#%.,\s\-+!\'"]+$/i', $plain) !== 1) {
                continue;
            }

            $kept[] = $property . ': ' . $value;
        }

        return implode('; ', $kept);
    }

    /**
     * Relative URLs and the schemes of ordinary links pass; `javascript:`, `data:`, `vbscript:`
     * and everything else with a scheme does not.
     */
    private function isHarmlessUrl(string $url): bool
    {
        // Browsers drop tabs and line breaks anywhere in a URL and control characters and spaces
        // in front of it, so "java\tscript:" is "javascript:" to them.
        $compact = (string) preg_replace('/[\x00-\x20\x7F]+/', '', $url);
        // U+00A0, U+1680, U+2000-U+200A, U+2028, U+2029, U+202F, U+205F, U+3000, U+FEFF in front of the scheme
        $compact = (string) preg_replace('/^(?:\xC2\xA0|\xE1\x9A\x80|\xE2\x80[\x80-\x8A\xA8\xA9\xAF]|\xE2\x81\x9F|\xE3\x80\x80|\xEF\xBB\xBF)+/', '', $compact);

        if (preg_match('/^([^\/?#:]*):/', $compact, $match) !== 1) {
            return true; // no scheme: relative to the page or the site
        }

        return in_array(strtolower($match[1]), self::URL_SCHEMES, true);
    }
}
