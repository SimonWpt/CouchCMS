<?php

declare(strict_types=1);

namespace CouchCMS\Template\Twig;

use Twig\Compiler;
use Twig\Node\Expression\FunctionExpression;
use Twig\Node\Node;

/** {{ name(params) }}: a Couch tag without content. Its parameters are not evaluated up front. */
final class TagFunctionExpression extends FunctionExpression
{
    public function couchName(): string
    {
        $name = $this->getAttribute('name');
        $name = is_string($name) ? $name : '';

        return str_starts_with($name, CouchExtension::PREFIX) ? substr($name, strlen(CouchExtension::PREFIX)) : $name;
    }

    /** @return list<array{0: ?string, 1: Node}> */
    public function couchArguments(): array
    {
        return TagTree::functionArguments($this->getNode('arguments'));
    }

    public function compile(Compiler $compiler): void
    {
        $compiler->raw('\KTwig::run(');
        NodeCompiler::tag($compiler, $this);
        $compiler->raw(')');
    }
}
