<?php

declare(strict_types=1);

namespace CouchCMS\Template\Twig\Convert;

/** Writes tags back in the legacy notation: for the few constructs that are kept as legacy code. */
final class LegacyPrinter
{
    private const array CONDITION_TAGS = ['if', 'else_if', 'while', 'not'];

    /**
     * @param array<string, string> $renames Variables that have another name in the converted files
     */
    public static function tag(Tag $tag, array $renames = []): string
    {
        $code = '<cms:' . $tag->name;
        $condition = in_array($tag->name, self::CONDITION_TAGS, true);
        foreach ($tag->params as $i => $param) {
            $code .= ' ';
            if ($param->name !== null) {
                $isVariable = $condition || ($tag->name === 'set' && $i === 0);
                $code .= ($isVariable ? $renames[$param->name] ?? $param->name : $param->name) . ($condition ? ' ' . ($param->op ?? '==') . ' ' : '=');
            } elseif ($param->kind === Param::NONE) {
                $code .= $param->op ?? '';
            }
            $code .= match ($param->kind) {
                Param::LITERAL => "'" . str_replace("'", "\\'", $param->value) . "'",
                Param::VARIABLE => $renames[$param->value] ?? $param->value,
                Param::SPECIAL => '"' . self::nodes($param->parts, $renames, true) . '"',
                default => '',
            };
        }
        if (!$tag->hasContent()) {
            return $code . ' />';
        }

        return $code . '>' . self::nodes($tag->children, $renames, false, true) . '</cms:' . $tag->name . '>';
    }

    /**
     * @param list<Tag|Text> $nodes
     * @param array<string, string> $renames
     * @param bool $quoted   Inside a parameter in double quotes
     * @param bool $afterTag Whether the nodes follow a tag directly
     */
    public static function nodes(array $nodes, array $renames = [], bool $quoted = false, bool $afterTag = false): string
    {
        $code = '';
        foreach ($nodes as $node) {
            if ($node instanceof Tag) {
                $code .= self::tag($node, $renames);
                $afterTag = true;

                continue;
            }
            $text = $quoted ? str_replace('"', '\\"', $node->text) : $node->text;
            // the parser drops one line break behind a tag: one that is meant to stay needs a second
            $code .= ($node->dropped || ($afterTag && str_starts_with($text, "\n")) ? "\n" : '') . $text;
            $afterTag = false;
        }

        return $code;
    }
}
