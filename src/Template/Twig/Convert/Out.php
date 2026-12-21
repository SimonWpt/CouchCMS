<?php

declare(strict_types=1);

namespace CouchCMS\Template\Twig\Convert;

/**
 * Collects the Twig source of one stretch of a template and takes care of the one rule in which the two
 * notations differ: the legacy parser drops the line break behind every tag, Twig only the one behind
 * `%}` and `#}`.
 */
final class Out
{
    /** The beginning of the file. */
    public const int START = 0;
    public const int TEXT = 1;

    /** `{{ … }}`: Twig keeps a line break behind it. */
    public const int PRINTED = 2;

    /** `{% … %}`: Twig drops a line break behind it. */
    public const int BLOCK = 3;

    private string $code = '';

    /**
     * @param bool $exact Whether the result has to be the same byte for byte, or only after runs of
     *                    white space are read as one blank
     * @param int $last   What stands in front of this stretch
     */
    public function __construct(private readonly bool $exact, private int $last = self::BLOCK) {}

    public function block(string $code): void
    {
        $this->code = self::closed($this->code);
        $this->code .= $code;
        $this->last = self::BLOCK;
    }

    /** @param string $code An output: it ends with " }}" */
    public function printed(string $code): void
    {
        $this->code = self::closed($this->code);
        $this->code .= $code;
        $this->last = self::PRINTED;
    }

    public function text(Text $text): void
    {
        $rest = $text->text;
        if ($text->dropped) {
            if ($this->last === self::PRINTED) {
                if ($rest === '' || !self::isBlank($rest[0])) {
                    // nothing but the line break stands between the output and what follows:
                    // "-}}" removes exactly that
                    $this->code = substr($this->code, 0, -2) . '-}}';
                } elseif ($this->exact) {
                    $this->code .= '{##}';
                }
                // (otherwise the line break stays in the page, next to white space that is there anyway)
            } elseif ($this->last !== self::BLOCK) {
                $this->code = self::closed($this->code) . '{##}';
            }
            $this->code .= "\n";
        } elseif ($this->last === self::BLOCK && $rest !== '' && $rest[0] === "\n") {
            // a line break that belongs to the text: Twig would drop it behind "%}"
            $this->code .= '{{ "\n" }}';
            $this->last = self::PRINTED;
            $rest = substr($rest, 1);
        }
        if ($rest !== '') {
            $this->code = (strpbrk($rest[0], '{%#') !== false ? self::closed($this->code) : $this->code) . self::protect($rest);
            $this->last = self::TEXT;
        }
    }

    /** The code of the stretch, ready to be followed by a tag of Twig. */
    public function code(): string
    {
        return self::closed($this->code);
    }

    /** Code whose text ends in a brace: together with the `{{` or `{%` that follows it, Twig would read something else. */
    private static function closed(string $code): string
    {
        return str_ends_with($code, '{') ? substr($code, 0, -1) . "{{ '{' }}" : $code;
    }

    /** Text in which Twig would read `{{`, `{%` or `{#` as its own. */
    public static function protect(string $text): string
    {
        if (preg_match_all('/\{[{%#]/', $text, $starts, PREG_OFFSET_CAPTURE) < 1) {
            return $text;
        }
        if (stripos($text, 'endverbatim') !== false) {
            return (string) preg_replace('/\{([{%#])/', "{{ '{\$1' }}", $text);
        }
        $from = $starts[0][0][1];
        // up to the last mark, be it an opening or a closing one (a tag may stand between the two)
        $to = $starts[0][count($starts[0]) - 1][1] + 2;
        if (preg_match_all('/[}%#]\}/', $text, $ends, PREG_OFFSET_CAPTURE, $from + 2) > 0) {
            $last = end($ends[0]);
            $to = $last !== false ? max($to, $last[1] + 2) : $to;
        }

        return substr($text, 0, $from) . '{% verbatim %}' . substr($text, $from, $to - $from) . '{% endverbatim %}' . substr($text, $to);
    }

    private static function isBlank(string $char): bool
    {
        return $char === ' ' || $char === "\t" || $char === "\n" || $char === "\r" || $char === "\0" || $char === "\x0B";
    }
}
