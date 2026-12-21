<?php

declare(strict_types=1);

namespace CouchCMS\Template\Twig\Convert;

/** Walks legacy templates and collects what the converter has to know before it writes anything. */
final class Usage
{
    private const array CONDITION_TAGS = ['if', 'else_if', 'while', 'not'];

    private const array MARKUP_TYPES = ['richtext', 'nicedit'];

    /** Tags whose named parameters become variables. */
    private const array PASSING_TAGS = ['set', 'embed', 'call', 'func', 'put'];

    /** Parameters that name the variable a tag puts its result into. */
    private const array RESULT_PARAMETERS = ['into', 'as', 'key', 'var'];

    /** @var array<string, int> How often a name stands where the converter writes a variable */
    public array $variables = [];

    /** @var array<string, array<string, true>> The types a field is defined with, by its name */
    public array $fields = [];

    /** @var array<string, true> Names the templates set themselves: with <cms:set>, as a parameter they pass on, as a result */
    public array $assigned = [];

    /**
     * @param list<Tag|Text> $nodes
     */
    public function add(array $nodes): void
    {
        foreach ($nodes as $node) {
            if ($node instanceof Tag) {
                $this->tag($node);
            }
        }
    }

    /**
     * Fields that are HTML wherever they are defined. A name the templates also use for a variable of
     * their own does not count: that variable may hold anything.
     *
     * @return list<string>
     */
    public function markup(): array
    {
        $out = [];
        foreach ($this->fields as $name => $types) {
            if (!isset($this->assigned[$name]) && array_diff(array_keys($types), self::MARKUP_TYPES) === []) {
                $out[] = (string) $name;
            }
        }

        return $out;
    }

    private function tag(Tag $tag): void
    {
        $condition = in_array($tag->name, self::CONDITION_TAGS, true);
        foreach ($tag->params as $i => $param) {
            if ($param->kind === Param::VARIABLE) {
                $this->count($param->value);
            } elseif ($param->kind === Param::SPECIAL) {
                $this->add($param->parts);
            }
            // left of a comparison, and what <cms:set> sets
            if ($param->name !== null && ($condition || ($tag->name === 'set' && $i === 0))) {
                $this->count($param->name);
            }
            if ($param->name !== null && !$condition) {
                if (in_array($tag->name, self::PASSING_TAGS, true)) {
                    $this->assigned[$param->name] = true;
                } elseif (in_array($param->name, self::RESULT_PARAMETERS, true) && $param->kind === Param::LITERAL) {
                    $this->assigned[trim($param->value)] = true;
                }
            }
        }
        if ($tag->name === 'editable') {
            $name = $tag->param('name');
            $type = $tag->param('type');
            if ($name !== null && $name->kind === Param::LITERAL && trim($name->value) !== '') {
                $this->fields[trim($name->value)][$type !== null && $type->kind === Param::LITERAL ? strtolower(trim($type->value)) : '?'] = true;
            }
        }
        $this->add($tag->children);
    }

    private function count(string $name): void
    {
        $this->variables[$name] = ($this->variables[$name] ?? 0) + 1;
    }
}
