<?php

declare(strict_types=1);

namespace CouchCMS\Template\Twig;

use Twig\Environment;
use Twig\Node\Expression\AbstractExpression;
use Twig\Node\Expression\ConstantExpression;
use Twig\Node\Expression\Filter\EscapeFilter;
use Twig\Node\Expression\FilterExpression;
use Twig\Node\Node;
use Twig\Node\Nodes;
use Twig\NodeVisitor\NodeVisitorInterface;

/**
 * Twig decides where a value has to be escaped; this visitor only swaps the HTML escaper it put there
 * (or the author wrote as `|e`) for the one that leaves existing entities alone (see HtmlEscaper).
 */
final class EscapeVisitor implements NodeVisitorInterface
{
    public const string FILTER = 'couch_escape';

    public function enterNode(Node $node, Environment $env): Node
    {
        return $node;
    }

    public function leaveNode(Node $node, Environment $env): Node
    {
        if (!$node instanceof EscapeFilter) {
            return $node;
        }

        $strategy = 'html';
        foreach ($node->getNode('arguments') as $argument) {
            $strategy = $argument instanceof ConstantExpression ? $argument->getAttribute('value') : null;
            break;
        }
        $inner = $node->getNode('node');
        if ($strategy !== 'html' || !$inner instanceof AbstractExpression) {
            return $node; // js, url, css, html_attr or a strategy computed at run time: Twig's own
        }

        $new = new FilterExpression($inner, $env->getFilter(self::FILTER) ?? throw new \LogicException('The escaping filter is not registered.'), new Nodes([]), $node->getTemplateLine());
        $source = $node->getSourceContext();
        if ($source !== null) {
            $new->setSourceContext($source);
        }

        return $new;
    }

    public function getPriority(): int
    {
        return 20; // after Twig's escaper (0)
    }
}
