<?php

declare(strict_types=1);

namespace CouchCMS\Template\Twig\Convert;

/** A legacy tag as the legacy parser read it. */
final readonly class Tag
{
    /**
     * @param list<Param> $params
     * @param list<Tag|Text> $children Text and tags between the opening and the closing tag
     */
    public function __construct(
        public string $name,
        public array $params,
        public array $children,
        public int $line,
    ) {}

    public function hasContent(): bool
    {
        return $this->children !== [];
    }

    /** The parameter with this name, or the n-th one without a name (counted from 0). */
    public function param(string|int $which): ?Param
    {
        $i = 0;
        foreach ($this->params as $param) {
            if (is_string($which) ? $param->name === $which : $param->name === null && $i++ === $which) {
                return $param;
            }
        }

        return null;
    }
}
