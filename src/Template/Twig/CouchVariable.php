<?php

declare(strict_types=1);

namespace CouchCMS\Template\Twig;

use Twig\Compiler;
use Twig\Node\Expression\Variable\ContextVariable;

/**
 * A variable read in a Twig file: Twig's own variables first (loop variables, macro arguments), then
 * Couch's context.
 */
final class CouchVariable extends ContextVariable
{
    public const array TWIG_OWN_NAMES = ['_self', '_context', '_charset'];

    public function compile(Compiler $compiler): void
    {
        $name = $this->getAttribute('name');
        if (!is_string($name) || in_array($name, self::TWIG_OWN_NAMES, true)) {
            parent::compile($compiler);

            return;
        }

        $compiler
            ->raw($this->isDefinedTestEnabled() ? '\KTwig::has($context, ' : '\KTwig::get($context, ')
            ->string($name)
            ->raw(')');
    }
}
