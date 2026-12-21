<?php

declare(strict_types=1);

namespace CouchCMS\Template\Twig;

use Twig\Error\Error;

/** Adds, to a message of Twig, what it means for someone who writes Couch tags in a Twig file. */
final class Hints
{
    public static function for(Error $error): string
    {
        $message = $error->getRawMessage();

        if (str_contains($message, 'Cannot assign to') || str_contains($message, 'A parameter name must be a string')) {
            return "A parameter whose name is not a plain word (data-id, aria-label) goes into a hash: ...{'data-id': 5}";
        }
        if (preg_match('/^Unknown "(end\w+)" tag/', $message, $m) === 1) {
            return sprintf('"%s" closes a tag that is not open here. A Couch tag without content has no end tag: it is written as {{ name(…) }}.', $m[1]);
        }
        if (preg_match('/^Unknown "([^"]+)" (tag|function)/', $message, $m) === 1) {
            return $m[2] === 'tag'
                ? sprintf('"%s" is neither a Twig tag nor a Couch tag. A Couch tag without content is written as a function: {{ %s(…) }}; the tag of an addon needs the addon to be enabled.', $m[1], $m[1])
                : sprintf('"%s" is neither a Twig function, nor a Couch tag, nor registered with $FUNCS->register_function().', $m[1]);
        }
        if (preg_match('/^Unexpected "(end\w+)" tag/', $message, $m) === 1) {
            return sprintf('"%s" closes a tag that is not open here. A Couch tag without content has no end tag: it is written as {{ name(…) }}.', $m[1]);
        }

        return '';
    }
}
