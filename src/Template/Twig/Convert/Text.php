<?php

declare(strict_types=1);

namespace CouchCMS\Template\Twig\Convert;

/**
 * Text between two tags. The legacy parser drops the line break that directly follows a tag; `$dropped`
 * says whether it did so in front of this text, so that the converter can write the line break again
 * (the file stays readable) and make Twig drop it as well.
 */
final readonly class Text
{
    public function __construct(public string $text, public bool $dropped = false) {}
}
