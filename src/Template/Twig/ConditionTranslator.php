<?php

declare(strict_types=1);

namespace CouchCMS\Template\Twig;

use Twig\Node\Expression\Binary\AndBinary;
use Twig\Node\Expression\Binary\EqualBinary;
use Twig\Node\Expression\Binary\GreaterBinary;
use Twig\Node\Expression\Binary\GreaterEqualBinary;
use Twig\Node\Expression\Binary\LessBinary;
use Twig\Node\Expression\Binary\LessEqualBinary;
use Twig\Node\Expression\Binary\NotEqualBinary;
use Twig\Node\Expression\Binary\OrBinary;
use Twig\Node\Expression\ConstantExpression;
use Twig\Node\Expression\Variable\ContextVariable;
use Twig\Node\Node;

/**
 * Turns a simple condition - comparisons of a variable with a constant or another variable, joined by
 * `and` / `or` - into the parameter list the legacy parser builds for `<cms:if a=='1' && b lt c>`.
 *
 * This is needed where a condition is stored instead of run: the function of a conditional field is kept
 * with the field, evaluated by the admin panel and translated to JavaScript there, which works on such a
 * list and not on compiled Twig. Anything else (a filter, a function call, arithmetic) is not translated.
 */
final class ConditionTranslator
{
    private const array COMPARISONS = [
        EqualBinary::class => '==',
        NotEqualBinary::class => '!=',
        LessBinary::class => '<',
        LessEqualBinary::class => '<=',
        GreaterBinary::class => '>',
        GreaterEqualBinary::class => '>=',
    ];

    /**
     * @return list<array{0: ?string, 1: ?string, 2: ?int, 3: ?string}>|null name, operator, kind of value, value
     */
    public static function translate(Node $expr): ?array
    {
        if ($expr instanceof AndBinary || $expr instanceof OrBinary) {
            $out = [];
            foreach (['left', 'right'] as $i => $side) {
                $child = $expr->getNode($side);
                $part = self::translate($child);
                if ($part === null) {
                    return null;
                }
                if ($i === 1) {
                    $out[] = [null, $expr instanceof AndBinary ? '&&' : '||', null, null];
                }
                // a group inside a group keeps its brackets, whatever the precedence rules of the reader
                $grouped = $child instanceof AndBinary || $child instanceof OrBinary;
                array_push($out, ...($grouped ? [[null, '(', null, null], ...$part, [null, ')', null, null]] : $part));
            }

            return $out;
        }

        $operator = self::COMPARISONS[$expr::class] ?? null;
        if ($operator !== null) {
            $name = self::variable($expr->getNode('left'));
            $value = self::value($expr->getNode('right'));

            return $name !== null && $value !== null ? [[$name, $operator, $value[0], $value[1]]] : null;
        }

        $value = self::value($expr);

        return $value !== null ? [[null, null, $value[0], $value[1]]] : null;
    }

    private static function variable(Node $node): ?string
    {
        if (!$node instanceof ContextVariable) {
            return null;
        }
        $name = $node->getAttribute('name');

        return is_string($name) && !in_array($name, CouchVariable::TWIG_OWN_NAMES, true) ? $name : null;
    }

    /** @return array{0: int, 1: string}|null */
    private static function value(Node $node): ?array
    {
        if ($node instanceof ConstantExpression) {
            $value = $node->getAttribute('value');
            if (is_bool($value)) {
                return [TagTree::LITERAL, $value ? '1' : '0'];
            }

            return is_scalar($value) ? [TagTree::LITERAL, (string) $value] : null;
        }
        $name = self::variable($node);

        return $name !== null ? [TagTree::VARIABLE, $name] : null;
    }
}
