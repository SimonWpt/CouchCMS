<?php

declare(strict_types=1);

namespace CouchCMS\Template\Twig;

use Twig\Compiler;
use Twig\Node\Node;
use Twig\Node\TextNode;

/**
 * Emits the PHP that builds, at the place of a Couch tag, the node the legacy parser would have built:
 * name, parameters and children. The tag implementation then runs on it unchanged.
 */
final class NodeCompiler
{
    private const string USE = 'use (&$context, $macros, $blocks)';

    /**
     * Tags that run only their children with certain names to collect the fields they define. For them
     * `{{ embed(…) }}` is a child called "embed". In every other tag it stays in the code around it, which
     * shares imported macros and ends as a whole at break() and continue().
     */
    private const array EMBEDS_APART = ['tile', 'globals'];

    private static int $counter = 0;

    public static function tag(Compiler $c, TagNode|TagFunctionExpression $tag): void
    {
        $parts = $tag->hasAttribute('couch_parts') ? $tag->getAttribute('couch_parts') : [];
        $parts = is_array($parts) ? $parts : [];

        $condition = $tag->hasAttribute('couch_condition') ? $tag->getAttribute('couch_condition') : null;

        $c->raw('\KTwig::node(')->string($tag->couchName())->raw(', [');
        foreach (is_array($condition) ? $condition : [] as $term) {
            if (is_array($term)) {
                $c->raw('\KTwig::condition(')->repr($term[0] ?? null)->raw(', ')->repr($term[1] ?? null)->raw(', ')->repr($term[2] ?? null)->raw(', ')->repr($term[3] ?? null)->raw('), ');
            }
        }
        foreach (is_array($condition) ? [] : $tag->couchArguments() as $i => [$name, $expr]) {
            $c->raw('\KTwig::attr(')->repr($name)->raw(', ');
            $kind = $name === TagTree::SPREAD ? TagTree::SPREAD : TagTree::kind($expr);
            if ($kind === TagTree::SPREAD) {
                // a hash of parameters, read every time the tag runs (it may sit inside a loop)
                $c->raw(TagTree::SPECIAL . ', new \KTwigExpr(function () ' . self::USE . ' { return ')->subcompile($expr)->raw('; })');
            } elseif ($kind === TagTree::LITERAL) {
                $value = $expr->getAttribute('value');
                $c->raw(TagTree::LITERAL . ', ')->string(is_bool($value) ? ($value ? '1' : '0') : (is_scalar($value) ? (string) $value : ''));
            } elseif ($kind === TagTree::VARIABLE) {
                // a bare name is handed over as a variable: tags like "incr" or "each" need the name
                $attrName = $expr->getAttribute('name');
                $c->raw(TagTree::VARIABLE . ', ')->string(is_string($attrName) ? $attrName : '')->raw(', $context');
            } elseif (isset($parts['arg' . $i]) && is_string($parts['arg' . $i])) {
                $c->raw(TagTree::SPECIAL . ', ');
                self::part($c, $tag, $parts['arg' . $i], 'part_param');
            } else {
                $c->raw(TagTree::SPECIAL . ', new \KTwigExpr(function () ' . self::USE . ' { return ')->subcompile($expr)->raw('; })');
            }
            $c->raw('), ');
        }
        $c->raw('], [');

        if ($tag instanceof TagNode) {
            $embedsApart = in_array($tag->couchName(), self::EMBEDS_APART, true);
            foreach (TagTree::children($tag->getNode('body'), $embedsApart) as $child) {
                if (is_array($child)) {
                    $text = self::plainText($child);
                    if (count($child) === 1 && $child[0] instanceof PartNode) {
                        self::part($c, $tag, $child[0]->block());
                    } elseif ($text !== null) {
                        $c->raw('\KTwig::text(')->string($text)->raw(')');
                    } else {
                        $c->raw('\KTwig::chunk(function () ' . self::USE . " {\n")->indent();
                        foreach ($child as $node) {
                            $c->subcompile($node);
                        }
                        $c->write("yield '';\n")->outdent()->write($embedsApart && count($child) === 1 && TagTree::isEmbed($child[0]) ? "}, 'embed')" : '})');
                    }
                } else {
                    self::tag($c, $child);
                }
                $c->raw(', ');
            }
        }
        // tags like "zebra" and "block" tell their nodes apart by an id that is the same on every run
        $id = 'tw' . hash('crc32b', $tag->getSourceContext()?->getName() ?? '') . '_' . $tag->getTemplateLine() . '_' . ++self::$counter;
        $c->raw('], ' . $tag->getTemplateLine() . ', ')->string($id)->raw($tag->hasAttribute('couch_stored') ? ', true)' : ')');
    }

    /**
     * The text of a run that holds nothing but text, or null. Such a run needs no compiled code.
     *
     * @param list<Node> $run
     */
    public static function plainText(array $run): ?string
    {
        $text = '';
        foreach ($run as $node) {
            if (!$node instanceof TextNode) {
                return null;
            }
            $data = $node->getAttribute('data');
            $text .= is_string($data) ? $data : '';
        }

        return $text;
    }

    /** A node that names a block of this template instead of holding compiled code: it can be stored. */
    private static function part(Compiler $c, Node $tag, string $block, string $as = 'part'): void
    {
        $source = $tag->getSourceContext();
        $c->raw('\KTwig::' . $as . '(')
            ->string($source?->getName() ?? '')->raw(', ')
            ->string($block)->raw(', ')
            ->string(md5($source?->getCode() ?? ''))
            ->raw(')');
    }
}
