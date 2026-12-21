<?php

declare(strict_types=1);

namespace CouchCMS\Template\Twig;

use Twig\Node\Expression\ArrayExpression;
use Twig\Node\Expression\ConstantExpression;
use Twig\Node\Expression\FunctionExpression;
use Twig\Node\Expression\Unary\SpreadUnary;
use Twig\Node\Expression\Variable\ContextVariable;
use Twig\Node\Node;
use Twig\Node\Nodes;
use Twig\Node\PrintNode;

/**
 * How a piece of parsed Twig maps onto Couch's node tree: which nodes are Couch tags (and become real
 * child nodes of the enclosing tag) and which are "everything else" (and become one chunk).
 */
final class TagTree
{
    /** The values of K_VAL_TYPE_* in couch/parser/parser.php. */
    public const int LITERAL = 1;
    public const int VARIABLE = 2;
    public const int SPECIAL = 3;

    /**
     * Stands in for the name of a parameter written as `...{'data-id': 5, 'aria-label': 'x'}`: a hash whose
     * entries become parameters of their own. This is how names that are not plain words are written.
     */
    public const string SPREAD = '...';

    private const array TWIG_OWN_NAMES = ['_self', '_context', '_charset'];

    /**
     * The content of a tag as a list of child tags and runs of other nodes.
     *
     * @param bool $embedsApart Give `{{ embed(…) }}` a run of its own, as `<cms:embed>` is a child of its own
     *                          (when the code of the tag is written; StoredPartsVisitor keeps it in its run)
     *
     * @return list<TagNode|TagFunctionExpression|list<Node>>
     */
    public static function children(Node $body, bool $embedsApart = false): array
    {
        $out = [];
        $run = [];
        foreach (self::flatten($body) as $node) {
            $tag = self::asTag($node);
            if ($tag === null && $embedsApart && self::isEmbed($node)) {
                if ($run !== []) {
                    $out[] = $run;
                }
                $out[] = [$node];
                $run = [];

                continue;
            }
            if ($tag === null) {
                $run[] = $node;
                continue;
            }
            if ($run !== []) {
                $out[] = $run;
                $run = [];
            }
            $out[] = $tag;
        }
        if ($run !== []) {
            $out[] = $run;
        }

        return $out;
    }

    /** Whether the node is `{{ embed(…) }}`: the function of the extension, not a tag. */
    public static function isEmbed(Node $node): bool
    {
        if (!$node instanceof PrintNode) {
            return false;
        }
        $expr = $node->getNode('expr');

        return $expr instanceof FunctionExpression && !$expr instanceof TagFunctionExpression && $expr->getAttribute('name') === 'embed';
    }

    public static function asTag(Node $node): TagNode|TagFunctionExpression|null
    {
        if ($node instanceof TagNode) {
            return $node;
        }
        if ($node instanceof PrintNode && $node->getNode('expr') instanceof TagFunctionExpression) {
            return $node->getNode('expr');
        }

        return null;
    }

    /** How a parameter is handed to the tag: as a constant, as the name of a variable, or computed when the tag asks. */
    public static function kind(Node $expr): int
    {
        if ($expr instanceof ConstantExpression) {
            return self::LITERAL;
        }
        if ($expr instanceof ContextVariable && !in_array($expr->getAttribute('name'), self::TWIG_OWN_NAMES, true)) {
            return self::VARIABLE;
        }

        return self::SPECIAL;
    }

    /**
     * The arguments of the function form, in order, with their names where given.
     *
     * @return list<array{0: ?string, 1: Node}>
     */
    public static function functionArguments(Node $arguments): array
    {
        $out = [];
        if ($arguments instanceof ArrayExpression) {
            foreach ($arguments->getKeyValuePairs() as $pair) {
                $key = $pair['key'];
                if ($pair['value'] instanceof SpreadUnary) {
                    $out[] = [self::SPREAD, $pair['value']->getNode('node')];

                    continue;
                }
                $name = $key instanceof ConstantExpression ? $key->getAttribute('value') : null;
                $out[] = [is_string($name) ? $name : null, $pair['value']];
            }

            return $out;
        }
        foreach ($arguments as $key => $node) {
            $out[] = $node instanceof SpreadUnary
                ? [self::SPREAD, $node->getNode('node')]
                : [is_string($key) ? $key : null, $node];
        }

        return $out;
    }

    /** @return list<Node> */
    private static function flatten(Node $body): array
    {
        if ($body::class !== Nodes::class && $body::class !== Node::class) {
            return [$body];
        }
        $out = [];
        foreach ($body as $child) {
            array_push($out, ...self::flatten($child));
        }

        return $out;
    }
}
