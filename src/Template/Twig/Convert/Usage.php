<?php

declare(strict_types=1);

namespace CouchCMS\Template\Twig\Convert;

/** Walks legacy templates and collects what the converter has to know before it writes anything. */
final class Usage
{
    private const array CONDITION_TAGS = ['if', 'else_if', 'while', 'not'];

    private const array MARKUP_TYPES = ['richtext', 'nicedit'];

    private const array TEXT_TYPES = ['text', 'textarea', 'richtext', 'nicedit'];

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

    /** @var array<string, true> Names that <cms:set> sets */
    public array $set = [];

    /** @var array<string, true> Names that <cms:set> fills with an array */
    public array $arrays = [];

    /** @var array<string, true> Names that get a text with white space at its ends, as far as the templates show it */
    private array $spaced = [];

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

    /**
     * Variables that hold text which may begin or end with white space: what an editor typed into a text
     * field, a captured part of a template, a constant written that way.
     *
     * @return list<string>
     */
    public function spaced(): array
    {
        $out = $this->spaced;
        foreach ($this->fields as $name => $types) {
            if (array_diff(array_keys($types), self::TEXT_TYPES) === []) {
                $out[$name] = true;
            }
        }

        return array_map(strval(...), array_keys($out));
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
        $first = $tag->params[0] ?? null;
        if ($tag->name === 'set' && $first !== null && $first->name !== null) {
            $this->set[$first->name] = true;
            $dot = strpos($first->name, '.');
            if ($dot !== false) {
                $this->arrays[substr($first->name, 0, $dot)] = true;
            } elseif ($tag->param('is_json') !== null) {
                $this->arrays[$first->name] = true;
            }
        }
        if (in_array($tag->name, self::PASSING_TAGS, true)) {
            foreach ($tag->params as $param) {
                if ($param->name !== null && $param->kind === Param::LITERAL && trim($param->value) !== $param->value) {
                    $this->spaced[$param->name] = true;
                }
            }
        }
        $into = $tag->param('into');
        if ($into !== null && $into->kind === Param::LITERAL) {
            if ($tag->param('is_json') !== null) {
                $this->arrays[trim($into->value)] = true;
            } elseif ($tag->name === 'capture') {
                $this->spaced[trim($into->value)] = true;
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
