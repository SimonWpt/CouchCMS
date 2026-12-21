<?php

declare(strict_types=1);

namespace CouchCMS\Template\Twig;

use Twig\Attribute\YieldReady;
use Twig\Compiler;
use Twig\Node\Node;

/**
 * Stands where a piece of template was moved into a block of its own, because the surrounding tag
 * stores its content for a later request (see StoredPartsVisitor).
 */
#[YieldReady]
final class PartNode extends Node
{
    public function __construct(string $block, int $line)
    {
        parent::__construct([], ['block' => $block], $line);
    }

    public function block(): string
    {
        $block = $this->getAttribute('block');

        return is_string($block) ? $block : '';
    }

    public function compile(Compiler $compiler): void
    {
        // Only ever compiled as a child of a tag, by NodeCompiler.
    }
}
