<?php

declare(strict_types=1);

namespace CouchCMS\Template\Twig;

use Twig\Environment;
use Twig\Node\Expression\Variable\ContextVariable;
use Twig\Node\Node;
use Twig\NodeVisitor\NodeVisitorInterface;

/** Replaces every read of a plain variable by one that also looks into Couch's context. */
final class VariableVisitor implements NodeVisitorInterface
{
    public function enterNode(Node $node, Environment $env): Node
    {
        return $node;
    }

    public function leaveNode(Node $node, Environment $env): Node
    {
        if ($node::class !== ContextVariable::class) {
            return $node;
        }

        $name = $node->getAttribute('name');
        $new = new CouchVariable(is_string($name) ? $name : '', $node->getTemplateLine());
        // `?:`, `??` and `is defined` work on copies of the node that carry these flags
        foreach (['always_defined', 'ignore_strict_check', 'is_defined_test'] as $attribute) {
            if ($node->hasAttribute($attribute)) {
                $new->setAttribute($attribute, $node->getAttribute($attribute));
            }
        }
        if ($node->isDefinedTestEnabled()) {
            $new->enableDefinedTest();
        }
        $source = $node->getSourceContext();
        if ($source !== null) {
            $new->setSourceContext($source);
        }

        return $new;
    }

    public function getPriority(): int
    {
        return 10;
    }
}
