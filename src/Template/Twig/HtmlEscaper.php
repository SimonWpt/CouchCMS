<?php

declare(strict_types=1);

namespace CouchCMS\Template\Twig;

use Stringable;
use Twig\Markup;

/**
 * HTML escaping for values that may already carry entities.
 *
 * Couch stores text that went through its input filter with entities in place ("Tom &amp; Jerry"), next
 * to values that were never filtered. Encoding the ampersand of an existing entity again would show the
 * entity as text. The result still never contains markup: `<`, `>`, `"`, `'` and a bare `&` are encoded.
 */
final class HtmlEscaper
{
    public static function escape(mixed $value, string $charset = 'UTF-8'): mixed
    {
        if ($value instanceof Markup) {
            return $value;
        }
        if ($value instanceof Stringable) {
            $value = (string) $value;
        }
        if (!is_string($value)) {
            return $value; // numbers, booleans, null, arrays: as Twig's own escaper
        }

        return new Markup(htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, $charset, false), $charset);
    }
}
