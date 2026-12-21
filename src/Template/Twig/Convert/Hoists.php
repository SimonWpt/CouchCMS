<?php

declare(strict_types=1);

namespace CouchCMS\Template\Twig\Convert;

/**
 * What has to stand in front of a tag: a parameter that holds a tag with content (a loop, say) has no
 * form inside a Twig expression, so its result is captured into a variable first.
 */
final class Hoists
{
    public string $code = '';
}
