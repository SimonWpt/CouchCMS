<?php

declare(strict_types=1);

namespace CouchCMS\Template\Twig;

use Twig\Environment;
use Twig\Node\BlockNode;
use Twig\Node\BodyNode;
use Twig\Node\Expression\AbstractExpression;
use Twig\Node\ModuleNode;
use Twig\Node\Node;
use Twig\Node\Nodes;
use Twig\Node\PrintNode;
use Twig\NodeVisitor\NodeVisitorInterface;

/**
 * Some Couch tags do not run their content but store it, and the admin panel runs it in a later request
 * (`config_list_view`, `config_form_view`). Stored nodes have to be plain data. Inside such a tag every
 * piece of Twig - content between child tags, and parameters that are computed - is therefore moved into
 * a block of its own, and the tag receives a node that only names the template and the block.
 */
final class StoredPartsVisitor implements NodeVisitorInterface
{
    private const array CONDITION_TAGS = ['if', 'else_if', 'while', 'not'];

    private ?ModuleNode $module = null;
    private int $depth = 0;
    private int $counter = 0;

    /** @var array<string, Node> */
    private array $blocks = [];

    /** @param list<string> $storingTags */
    public function __construct(private readonly array $storingTags) {}

    public function enterNode(Node $node, Environment $env): Node
    {
        if ($node instanceof ModuleNode) {
            $this->module = $node;
            $this->depth = 0;
            $this->counter = 0;
            $this->blocks = [];
        } elseif ($node instanceof TagNode && $this->stores($node)) {
            ++$this->depth;
        }

        return $node;
    }

    public function leaveNode(Node $node, Environment $env): Node
    {
        if ($node instanceof ModuleNode) {
            if ($this->blocks !== []) {
                // a template without blocks of its own has a node here that takes no children
                $node->setNode('blocks', new Nodes([...iterator_to_array($node->getNode('blocks')), ...$this->blocks]));
                $this->blocks = [];
            }

            return $node;
        }

        // Every tag written inside a storing tag is converted, however deep and whatever Twig stands in
        // between: any of them may be what gets stored. Inner tags are left first, so a piece of Twig
        // that is moved already refers to the parts of the tags it contains.
        if ($this->depth > 0 && ($node instanceof TagNode || $node instanceof TagFunctionExpression)) {
            $this->convert($node);
        }
        if ($node instanceof TagNode && $this->stores($node)) {
            --$this->depth;
        }

        return $node;
    }

    public function getPriority(): int
    {
        return 30; // last: escaping and variables are in place in what gets moved
    }

    /**
     * Whether what stands inside a tag is kept beyond the request. Besides the tags on the list this is a
     * function without a name that goes into a variable (`{% func _into='cond' … %}`): that is how the
     * function of a conditional field is written, and `editable` stores it with the field.
     */
    private function stores(TagNode $tag): bool
    {
        if (in_array($tag->couchName(), $this->storingTags, true)) {
            return true;
        }
        if ($tag->couchName() !== 'func') {
            return false;
        }
        foreach ($tag->couchArguments() as [$name]) {
            if ($name === '_into') {
                return true;
            }
        }

        return false;
    }

    private function convert(TagNode|TagFunctionExpression $tag): void
    {
        // A simple condition is stored the way the legacy parser writes it: the admin panel translates
        // the function of a conditional field to JavaScript, and can do that with nothing else.
        $arguments = $tag->couchArguments();
        if (in_array($tag->couchName(), self::CONDITION_TAGS, true) && count($arguments) === 1 && $arguments[0][0] === null) {
            $condition = ConditionTranslator::translate($arguments[0][1]);
            if ($condition !== null) {
                $tag->setAttribute('couch_condition', $condition);
            }
        }

        $parts = [];
        foreach ($tag->couchArguments() as $i => [$name, $expr]) {
            // (a hash of parameters is read once, when the tag is stored: see KTwig::node())
            if ($name !== TagTree::SPREAD && !$tag->hasAttribute('couch_condition') && TagTree::kind($expr) === TagTree::SPECIAL && $expr instanceof AbstractExpression) {
                $parts['arg' . $i] = $this->block([new PrintNode($expr, $expr->getTemplateLine())], $expr->getTemplateLine());
            }
        }
        $tag->setAttribute('couch_parts', $parts);
        $tag->setAttribute('couch_stored', true);

        if (!$tag instanceof TagNode) {
            return;
        }

        $body = [];
        foreach (TagTree::children($tag->getNode('body')) as $child) {
            if (!is_array($child)) {
                $body[] = $child instanceof TagFunctionExpression ? new PrintNode($child, $child->getTemplateLine()) : $child;
            } elseif (NodeCompiler::plainText($child) !== null || (count($child) === 1 && $child[0] instanceof PartNode)) {
                array_push($body, ...$child);
            } else {
                $body[] = new PartNode($this->block($child, $child[0]->getTemplateLine()), $child[0]->getTemplateLine());
            }
        }
        $tag->setNode('body', new Nodes($body));
    }

    /**
     * @param list<Node> $nodes
     */
    private function block(array $nodes, int $line): string
    {
        $module = $this->module ?? throw new \LogicException('A Couch tag outside of a template.');
        $source = $module->getSourceContext();

        // unique across a template and the templates it extends
        $name = '_couch_part_' . hash('crc32b', $source?->getName() ?? '') . '_' . ++$this->counter;
        $block = new BodyNode([new BlockNode($name, new Nodes($nodes), $line)], [], $line);
        if ($source !== null) {
            $block->setSourceContext($source);
        }
        $this->blocks[$name] = $block;

        return $name;
    }
}
