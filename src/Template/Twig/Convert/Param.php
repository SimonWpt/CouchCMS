<?php

declare(strict_types=1);

namespace CouchCMS\Template\Twig\Convert;

/**
 * One parameter of a legacy tag, or one term of a condition (`a == '1'`, `&&`, `(`, a value alone).
 */
final readonly class Param
{
    public const int NONE = 0;
    public const int LITERAL = 1;
    public const int VARIABLE = 2;
    public const int SPECIAL = 3;

    /**
     * @param ?string $name   The name left of the operator, if any
     * @param ?string $op     `=` for a parameter; a comparison, `&&`, `||`, `(` or `)` in a condition
     * @param int $kind       What the value is: nothing, a constant, the name of a variable, or text with tags in it
     * @param string $value   The constant or the name
     * @param list<Tag|Text> $parts The text and tags of a value of the kind SPECIAL
     */
    public function __construct(
        public ?string $name,
        public ?string $op,
        public int $kind,
        public string $value = '',
        public array $parts = [],
    ) {}
}
