<?php

declare(strict_types=1);

namespace CouchCMS\Template\Twig\Convert;

/** A piece of a Twig expression, with what the printer needs to know to combine it with others. */
final readonly class Expr
{
    public const int CONSTANT = 1;
    public const int VARIABLE = 2;

    /** The call of a tag: what it returns is HTML and is never escaped. */
    public const int CALL = 3;

    /** Several pieces joined with `~`. */
    public const int JOINED = 4;

    /** Anything that needs brackets next to an operator. */
    public const int OTHER = 5;

    /**
     * @param string $variable For a variable: its name in the legacy file
     * @param bool $tidy       Whether the value cannot begin or end with white space
     * @param string $text     For a constant: the text itself
     */
    public function __construct(
        public string $code,
        public int $kind,
        public string $variable = '',
        public bool $tidy = false,
        public string $text = '',
    ) {}

    public static function constant(string $text): self
    {
        return new self(Dialect::string($text), self::CONSTANT, '', trim($text) === $text, $text);
    }

    /** The expression as an operand of `~`, a comparison or a filter. */
    public function operand(): string
    {
        return $this->kind === self::OTHER ? '(' . $this->code . ')' : $this->code;
    }
}
