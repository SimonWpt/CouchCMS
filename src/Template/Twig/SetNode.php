<?php

declare(strict_types=1);

namespace CouchCMS\Template\Twig;

use Twig\Attribute\YieldReady;
use Twig\Compiler;
use Twig\Node\Node;

/**
 * {% set name = expression %} and {% set name %}…{% endset %}: writes to Couch's context, where the
 * value stays until the end of the request.
 */
#[YieldReady]
final class SetNode extends Node
{
    public function __construct(string $name, ?Node $value, ?Node $body, int $line)
    {
        parent::__construct(array_filter(['value' => $value, 'body' => $body]), ['name' => $name], $line);
    }

    public function compile(Compiler $compiler): void
    {
        $name = $this->getAttribute('name');
        $compiler->addDebugInfo($this)->write('\KTwig::set(')->string(is_string($name) ? $name : '')->raw(', ');
        if ($this->hasNode('value')) {
            $compiler->subcompile($this->getNode('value'));
        } else {
            // captured content is markup, as in Twig
            $compiler->raw("new \\Twig\\Markup(implode('', iterator_to_array((function () use (&\$context, \$macros, \$blocks) {\n")->indent();
            $compiler->subcompile($this->getNode('body'));
            $compiler->write("yield '';\n")->outdent()->write("})(), false)), 'UTF-8')");
        }
        $compiler->raw(");\n");
    }
}
