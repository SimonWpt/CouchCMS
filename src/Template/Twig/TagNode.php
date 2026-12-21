<?php

declare(strict_types=1);

namespace CouchCMS\Template\Twig;

use Twig\Attribute\YieldReady;
use Twig\Compiler;
use Twig\Node\Node;

/** {% name params %} … {% endname %}: a Couch tag with content. */
#[YieldReady]
final class TagNode extends Node
{
    /**
     * @param list<array{0: ?string, 1: Node}> $arguments
     */
    public function __construct(string $name, array $arguments, Node $body, int $line)
    {
        $nodes = ['body' => $body];
        $names = [];
        foreach ($arguments as $i => [$argName, $expr]) {
            $nodes['arg' . $i] = $expr;
            $names[] = $argName;
        }
        parent::__construct($nodes, ['couch_name' => $name, 'couch_arg_names' => $names, 'couch_parts' => []], $line);
    }

    public function couchName(): string
    {
        $name = $this->getAttribute('couch_name');

        return is_string($name) ? $name : '';
    }

    /** @return list<array{0: ?string, 1: Node}> */
    public function couchArguments(): array
    {
        $out = [];
        $names = $this->getAttribute('couch_arg_names');
        foreach (is_array($names) ? array_values($names) : [] as $i => $name) {
            $out[] = [is_string($name) ? $name : null, $this->getNode('arg' . $i)];
        }

        return $out;
    }

    public function compile(Compiler $compiler): void
    {
        $compiler->addDebugInfo($this)->write('yield (string) \KTwig::run(');
        NodeCompiler::tag($compiler, $this);
        $compiler->raw(");\n");
    }
}
