<?php

declare(strict_types=1);

namespace CouchCMS\Template\Twig;

use Twig\Compiler;
use Twig\Node\Expression\FunctionExpression;

/**
 * A call of a function the site registered as returning HTML. The result is marked as markup when the
 * function returns, so it stays markup when it is assigned first and printed later.
 */
final class MarkupFunctionExpression extends FunctionExpression
{
    public function compile(Compiler $compiler): void
    {
        $compiler->raw('\KTwig::markup(');
        parent::compile($compiler);
        $compiler->raw(')');
    }
}
