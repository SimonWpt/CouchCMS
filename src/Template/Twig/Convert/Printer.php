<?php

declare(strict_types=1);

namespace CouchCMS\Template\Twig\Convert;

use CouchCMS\Template\Twig\FormatConfig;

/**
 * Writes a legacy template, as the legacy parser read it, in Twig.
 *
 * The result is meant to be read and maintained, so the printer prefers Twig's own forms (`if`, `set`,
 * `{{ name }}`, `a ~ b`) and falls back to the form every Couch tag has (`{% name … %}` or
 * `{{ name(…) }}`) for the rest. What has no Twig form at all is kept as legacy code and reported.
 */
final class Printer
{
    private const array CONDITION_TAGS = ['if', 'else_if', 'while', 'not'];

    private const array COMPARISONS = [
        '=' => '==', '==' => '==', 'eq' => '==',
        '!=' => '!=', 'ne' => '!=',
        'lt' => '<', 'gt' => '>', 'le' => '<=', 'ge' => '>=',
    ];

    /**
     * The tags in which `<cms:set>` without a scope sets a value that is gone behind the tag
     * (KContext::$support_scope in couch/parser/parser.php).
     */
    private const array SCOPES = [
        'test', 'repeat', 'hide', 'each', 'pages', 'folder', 'folders', 'listfolders', 'dropdownfolders', 'parentfolders',
        'breadcrumbs', 'archives', 'form', 'paypal_processor', 'search', 'comments', 'query', 'link', 'calendar', 'weeks',
        'days', 'entries', 'templates', 'capture', 'do_shortcodes', 'nested_pages', 'parent_nested_pages', 'nested_crumbs',
        'menu', 'config_list_view', 'config_form_view', 'exif', 'paginator', 'list_options', 'send_mail', 'get_custom_field',
        'get_field', 'while',
    ];

    /**
     * Tags whose content does not end up as markup in which runs of white space read as one blank: a line
     * break in it becomes <br />, or stands in a JSON or JavaScript string, an attribute or a variable.
     * Their content is always written to give the same bytes. (A mail with html='1' is markup again.)
     */
    private const array EXACT_CONTENT = ['nl2br', 'escape_json', 'addslashes', 'html_encode', 'capture', 'send_mail', 'alt_body'];

    /**
     * Of these, the ones a formatter must not indent the content of: it would show in a mail, a string of
     * JavaScript and the like. (`capture` holds markup as a rule and is looked at.)
     */
    private const array GUARDED = ['nl2br', 'escape_json', 'addslashes', 'html_encode', 'send_mail', 'alt_body'];

    /** The tags of SCOPES that run their content once. */
    private const array RUN_ONCE = [
        'test', 'hide', 'link', 'form', 'paypal_processor', 'capture', 'do_shortcodes', 'config_list_view', 'config_form_view',
        'exif', 'send_mail', 'get_custom_field', 'get_field',
    ];

    /** Tags that never put out white space in front of or behind what they return. */
    private const array TIDY_TAGS = [
        'add', 'sub', 'mul', 'div', 'mod', 'not', 'is', 'exists', 'empty', 'not_empty', 'arr_val_exists', 'arr_count', 'strlen',
        'link', 'admin_link', 'number_format', 'random_name', 'urlencode', 'get_route_link', 'route_link',
    ];

    /** Tags that take the name of a variable, not its value, as their first parameter. */
    private const array NAME_TAGS = ['incr', 'decr'];

    /** @var list<Note> */
    private array $notes = [];

    private int $temps = 0;

    /** Inside the function of a conditional field: the admin panel reads its conditions as Couch tags. */
    private int $stored = 0;

    /** Inside a tag that is kept from the formatter as a whole */
    private bool $guarded = false;

    /** @var list<array<string, int>> One entry per enclosing tag with a scope: what was set in it, and where */
    private array $frames = [];

    /** @var list<array{int, string}> The same tags: a number of their own, and their name */
    private array $open = [];

    private int $opened = 0;

    /** @var array<string, list<int>> Where a variable was set so far: the numbers of the tags, 0 for outside of all */
    private array $setIn = [];

    /** @var array<string, array{int, string}> Variables set inside a tag that has ended: line and tag */
    private array $outlived = [];

    /** @var array<string, true> */
    private array $renamed = [];

    private int $globals = 0;

    /** The line of the tag that is being written. */
    private int $line = 0;

    /** How deep inside the branches of conditions, counted from the enclosing tag with a scope */
    private int $branches = 0;

    /** @var list<array<string, true>> One entry per frame: what is certainly set at this point */
    private array $certain = [];

    /** @var list<array<string, true>> One entry per frame: what was read before it was certainly set */
    private array $early = [];

    /** @var array<string, string>|null Variables that become part of the output being written, with their code; null outside of one */
    private ?array $printed = null;

    /** @var array<string, true> */
    private array $arraysNoted = [];

    /**
     * @param string $temp Start of the names for captured parameters; different for every file, so that
     *                     a file embedded in between cannot overwrite them
     * @param bool $exact  The page has to be the same byte for byte
     * @param bool $raw    Add `|raw` where a value may hold HTML that the legacy notation put out as it is
     */
    public function __construct(
        private readonly Dialect $dialect,
        private readonly Site $site,
        private readonly string $temp = 'tmp_',
        private readonly bool $exact = false,
        private readonly bool $raw = true,
    ) {}

    /**
     * @param list<Tag|Text> $nodes
     */
    public function print(array $nodes): string
    {
        $code = $this->extending($nodes) ?? $this->body($nodes, $this->exact, Out::START);
        if ($this->globals > 0) {
            $this->notes[] = new Note(Note::INFO, 0, sprintf(
                "The scope 'global' was removed from %d <cms:set>: in Twig a value is valid to the end of the request anyway.",
                $this->globals,
            ));
        }

        return $code;
    }

    /** @return list<Note> */
    public function notes(): array
    {
        return $this->notes;
    }

    /**
     * A file that begins with <cms:extends>: Couch hands the tag the <cms:block>s that follow it anywhere in
     * the file and drops the rest (KFuncs::_handle_extends).
     *
     * @param list<Tag|Text> $nodes
     */
    private function extending(array $nodes): ?string
    {
        $extends = ($nodes[0] ?? null) instanceof Text ? $nodes[1] ?? null : $nodes[0] ?? null;
        if (!$extends instanceof Tag || $extends->name !== 'extends' || !$this->dialect->isTag('extends')) {
            return null;
        }
        $hoists = new Hoists();
        $arguments = $this->arguments($extends, $hoists, true) ?? '';
        $code = '';
        $dropped = null;
        foreach ($nodes as $node) {
            if ($node instanceof Tag && $node->name === 'block') {
                $out = new Out($this->exact);
                $this->statement($node, $out, $this->exact);
                $code .= $out->code() . "\n";
            } elseif ($node !== $extends && ($node instanceof Tag || trim($node->text) !== '')) {
                $dropped ??= $node instanceof Tag ? $node->line : 1;
            }
        }
        if ($dropped !== null) {
            $this->notes[] = new Note(Note::INFO, $dropped, 'What stands outside of the <cms:block>s in a file with <cms:extends> is never shown and was left out.');
        }
        $name = $this->dialect->block('extends');

        return $hoists->code . '{% ' . $name . ' ' . $arguments . " %}\n" . $code . '{% end' . $name . " %}\n";
    }

    // ------------------------------------------------------------------ statements

    /**
     * @param list<Tag|Text> $nodes
     */
    private function body(array $nodes, bool $exact, int $after = Out::BLOCK): string
    {
        $out = new Out($exact, $after);
        foreach ($nodes as $node) {
            if ($node instanceof Text) {
                $out->text($node);
            } else {
                $this->statement($node, $out, $exact);
            }
        }

        return $out->code();
    }

    private function statement(Tag $tag, Out $out, bool $exact): void
    {
        $this->line = $tag->line;
        if ($tag->name === 'extends' && $this->dialect->isTag('extends')) {
            $this->notes[] = new Note(Note::INFO, $tag->line, '<cms:extends> works only as the first tag of a file. It had no effect here and was left out.');
            $out->block('{# cms:extends had no effect here #}');

            return;
        }
        // <cms:show "text <cms:tag /> text" />: the same as its parts standing in the template
        $only = $tag->params[0] ?? null;
        if ($tag->name === 'show' && !$tag->hasContent() && count($tag->params) === 1 && $only !== null
            && $only->name === null && $only->kind === Param::SPECIAL && $this->dialect->isTag('show')
            && (count($parts = self::trimmedParts($only->parts)) > 1 || (($parts[0] ?? null) instanceof Tag && $parts[0]->name === 'show'))) {
            foreach ($parts as $part) {
                if ($part instanceof Text) {
                    $out->text($part);
                } else {
                    $this->statement($part, $out, $exact);
                }
            }

            return;
        }

        $state = $this->state();
        try {
            $this->known($tag);
            [$code, $kind] = match ($tag->name) {
                'if' => $this->ifStatement($tag, $exact),
                'show' => $this->showStatement($tag, $exact),
                'set' => $this->setStatement($tag, $exact),
                'embed' => $this->embedStatement($tag, $exact),
                default => $this->generic($tag, $exact),
            };
        } catch (NoTwigForm $e) {
            $this->restore($state);
            $this->notes[] = new Note(Note::KEPT, $tag->line, sprintf('<cms:%s> %s. It was kept as legacy code.', $tag->name, $e->getMessage()));
            $code = '{{ ' . $this->dialect->function('embed') . '(code=' . Dialect::string(LegacyPrinter::tag($tag, $this->site->renames)) . ') }}';
            $kind = Out::PRINTED;
        }
        if ($kind === Out::BLOCK) {
            $out->block($code);
        } else {
            $out->printed($code);
        }
    }

    /**
     * The form every tag has: a block with content, a function without.
     *
     * @return array{string, int}
     */
    private function generic(Tag $tag, bool $exact): array
    {
        if ($tag->name === 'php') {
            $this->notes[] = new Note(Note::INFO, $tag->line, '<cms:php> is not available in this fork, in either notation.');
        }
        if ($tag->name === 'func' && $tag->param('_into') !== null && !$this->readable($tag->children)) {
            throw new NoTwigForm('is the function of a conditional field, and the admin panel cannot turn one of its conditions into JavaScript if it is written in Twig');
        }
        $hoists = new Hoists();
        $condition = in_array($tag->name, self::CONDITION_TAGS, true);
        $arguments = $condition ? $this->condition($tag->params, null) : $this->arguments($tag, $hoists, $tag->hasContent());

        if (!$tag->hasContent() && $arguments !== null) {
            return [$hoists->code . '{{ ' . $this->dialect->function($tag->name) . '(' . $arguments . ') }}', Out::PRINTED];
        }
        // (a parameter without a name behind one with a name: the function form of Twig does not take that)
        $arguments ??= $this->arguments($tag, $hoists, true) ?? '';
        $name = $this->dialect->block($tag->name);

        $guarded = $this->guarded;
        $guards = !$this->exact && !$guarded && in_array($tag->name, self::GUARDED, true) && !self::isHtmlMail($tag);
        $this->guarded = $guarded || $guards;
        try {
            $inside = $this->inside($tag, $exact);
        } finally {
            $this->guarded = $guarded;
        }
        if ($tag->name === 'capture' && !$this->exact && !$guarded) {
            $guards = preg_match('~<[A-Za-z!/]~', $inside) !== 1 && !str_contains($inside, FormatConfig::OFF);
        }
        $code = '{% ' . $name . ($arguments !== '' ? ' ' . $arguments : '') . ' %}' . $inside . '{% end' . $name . ' %}';
        if ($guards && str_contains($inside, "\n")) {
            // (Twig drops the line break behind the end tag, and behind the comment the one that was there)
            $code = FormatConfig::OFF . $code . "\n" . FormatConfig::ON;
        }

        return [$hoists->code . $code, Out::BLOCK];
    }

    private static function isHtmlMail(Tag $tag): bool
    {
        return $tag->name === 'send_mail' && trim($tag->param('html')->value ?? '') === '1';
    }

    /**
     * Whether the bridge can hand the conditions of a function on as Couch's own (see ConditionTranslator):
     * comparisons of variables with constants or variables, no tags in them.
     *
     * @param list<Tag|Text> $nodes
     */
    private function readable(array $nodes): bool
    {
        $isName = fn(?string $name): bool => $name === null || Dialect::isName($this->site->rename($name) ?? $name);
        foreach ($nodes as $node) {
            if (!$node instanceof Tag || $node->name === 'alt_js') {
                continue;
            }
            if (in_array($node->name, self::CONDITION_TAGS, true)) {
                foreach ($node->params as $param) {
                    if ($param->kind === Param::SPECIAL || !$isName($param->name) || ($param->kind === Param::VARIABLE && !$isName($param->value))) {
                        return false;
                    }
                }
            }
            if (!$this->readable($node->children)) {
                return false;
            }
        }

        return true;
    }

    private function inside(Tag $tag, bool $exact): string
    {
        $exact = $exact || (in_array($tag->name, self::EXACT_CONTENT, true) && !self::isHtmlMail($tag));
        $branches = $this->branches;
        $stores = $tag->name === 'func' && $tag->param('_into') !== null;
        $scoped = in_array($tag->name, self::SCOPES, true);
        if ($stores) {
            ++$this->stored;
        }
        if ($scoped) {
            $this->frames[] = [];
            $this->open[] = [++$this->opened, $tag->name];
            $this->certain[] = [];
            $this->early[] = [];
            $this->branches = 0;
        } elseif ($tag->name === 'if') {
            ++$this->branches;
        }
        try {
            return $this->body($tag->children, $exact);
        } finally {
            $this->branches = $branches;
            if ($scoped) {
                array_pop($this->open);
                array_pop($this->certain);
                $early = array_pop($this->early) ?? [];
                $loop = $this->enclosingLoop();
                foreach (array_pop($this->frames) ?? [] as $name => $line) {
                    $name = (string) $name;
                    $this->outlived[$name] = [$line, $tag->name];
                    if ($loop !== null && isset($early[$name])) {
                        $this->notes[] = new Note(Note::SCOPE, $line, sprintf(
                            '"%s" is set inside <cms:%s>, which runs again and again inside <cms:%s>. In the legacy notation the value was gone each time; in Twig the next run begins with the value of the one before.',
                            $name,
                            $tag->name,
                            $loop,
                        ));
                    }
                }
            }
            if ($stores) {
                --$this->stored;
            }
        }
    }

    private function enclosingLoop(): ?string
    {
        foreach (array_reverse($this->open) as [, $name]) {
            if (!in_array($name, self::RUN_ONCE, true)) {
                return $name;
            }
        }

        return null;
    }

    /**
     * The nodes of one branch of a condition: what is set in it is not certain to be set behind it.
     *
     * @param list<Tag|Text> $nodes
     */
    private function branch(array $nodes, bool $exact): string
    {
        ++$this->branches;
        try {
            return $this->body($nodes, $exact);
        } finally {
            --$this->branches;
        }
    }

    /**
     * @return array{string, int}
     */
    private function ifStatement(Tag $tag, bool $exact): array
    {
        $sections = $this->stored > 0 ? null : self::sections($tag);
        if ($sections === null) {
            // kept as Couch's own tag: {% cms_if … %}…{{ cms_else() }}…{% endcms_if %}
            return $this->generic($tag, $exact);
        }

        return [$this->chain($sections, 0, $exact), Out::BLOCK];
    }

    /**
     * @param non-empty-list<array{Tag, list<Tag|Text>}> $sections
     */
    private function chain(array $sections, int $from, bool $exact): string
    {
        $hoists = new Hoists();
        $code = '{% if ' . $this->condition($sections[$from][0]->params, $hoists) . ' %}' . $this->branch($sections[$from][1], $exact);
        for ($i = $from + 1, $n = count($sections); $i < $n; ++$i) {
            [$head, $nodes] = $sections[$i];
            if ($head->name === 'else') {
                $code .= '{% else %}' . $this->branch($nodes, $exact);

                continue;
            }
            $state = $this->state();
            try {
                $code .= '{% elseif ' . $this->condition($head->params, null) . ' %}' . $this->branch($nodes, $exact);
            } catch (NoTwigForm) {
                // its condition needs something captured first: that must not happen before it is its turn
                $this->restore($state);
                $code .= '{% else %}' . $this->chain($sections, $i, $exact);

                break;
            }
        }

        return $hoists->code . $code . '{% endif %}';
    }

    /**
     * The content of an `if`, cut at its `else_if` and `else`: null if it is not built the way Twig's `if` is
     * (an `else` that is not the last one).
     *
     * @return non-empty-list<array{Tag, list<Tag|Text>}>|null
     */
    private static function sections(Tag $if): ?array
    {
        $sections = [];
        $head = $if;
        $nodes = [];
        $closed = false;
        foreach ($if->children as $child) {
            if ($child instanceof Tag && ($child->name === 'else' || $child->name === 'else_if')) {
                if ($closed || $child->hasContent() || ($child->name === 'else' && $child->params !== [])) {
                    return null;
                }
                $closed = $child->name === 'else';
                $sections[] = [$head, $nodes];
                $head = $child;
                $nodes = [];

                continue;
            }
            $nodes[] = $child;
        }
        $sections[] = [$head, $nodes];

        return $sections;
    }

    /**
     * @return array{string, int}
     */
    private function showStatement(Tag $tag, bool $exact): array
    {
        $param = $tag->params[0] ?? null;
        if ($tag->hasContent() || count($tag->params) !== 1 || $param === null || $param->name !== null || $param->kind === Param::NONE) {
            return $this->generic($tag, $exact);
        }
        $hoists = new Hoists();
        $before = $this->printed;
        $this->printed = [];
        try {
            $value = $this->value($param, $hoists);
            if ($exact && $value->kind === Expr::VARIABLE) {
                $value = new Expr(self::trimmed($value)->code, Expr::VARIABLE, $value->variable);
            }
            $code = $this->output($value, $tag->line);
        } finally {
            $this->printed = $before;
        }

        return [$hoists->code . '{{ ' . $code . ' }}', Out::PRINTED];
    }

    /** A value as it stands between `{{` and `}}`: the legacy notation never escapes. */
    private function output(Expr $value, int $line): string
    {
        if ($value->kind === Expr::CONSTANT || $value->kind === Expr::CALL) {
            return $value->code;
        }
        if ($value->kind !== Expr::VARIABLE) {
            // (the variables in it are escaped one by one where that was asked for: the rest is the author's own HTML)
            foreach ($this->printed ?? [] as $name => $code) {
                $this->notes[] = new Note(Note::RAW, $line, $this->raw
                    ? sprintf('"%s" is part of an expression that got |raw: the legacy notation does not escape. Write %s|e in it if the value is plain text.', $name, $code)
                    : sprintf('"%s" is escaped now inside an expression: if it holds HTML that is meant to be shown as such, take the |e behind it away.', $name));
            }

            return '(' . $value->code . ')|raw';
        }
        if ($this->site->isMarkup($value->variable) || $this->site->isPlain($value->variable)) {
            return $value->code;
        }
        if (!$this->raw) {
            $this->notes[] = new Note(Note::RAW, $line, sprintf('"%s" is escaped now: if it holds HTML that is meant to be shown as such, write {{ %s|raw }}.', $value->variable, $value->code));

            return $value->code;
        }
        $this->notes[] = new Note(Note::RAW, $line, sprintf('"%s" got |raw: the legacy notation does not escape. Remove it if the value is plain text.', $value->variable));

        return $value->code . '|raw';
    }

    /**
     * @return array{string, int}
     */
    private function setStatement(Tag $tag, bool $exact): array
    {
        $first = $tag->params[0] ?? null;
        if ($tag->hasContent() || $first === null || $first->name === null || $first->kind === Param::NONE || str_starts_with($first->name, 'k_')) {
            return $this->generic($tag, $exact);
        }
        $scope = '';
        $unnamed = 0;
        foreach (array_slice($tag->params, 1) as $param) {
            $isScope = $param->name === 'scope' || ($param->name === null && $unnamed++ === 0);
            $given = strtolower(trim($param->value));
            if (!$isScope || $param->kind !== Param::LITERAL || !in_array($given, ['', 'global', 'parent', 'local'], true)) {
                return $this->generic($tag, $exact); // is_json, or a scope that is computed
            }
            $scope = $given;
        }

        $capture = null;
        $trim = false;
        $value = "''";
        if ($first->kind === Param::SPECIAL) {
            // (a parameter is handed to its tag without the white space at its ends)
            $parts = self::trimmedParts($first->parts);
            $state = $this->state();
            try {
                $value = self::trimmed($this->joined($parts, null))->code;
            } catch (NoTwigForm) {
                $this->restore($state);
                $capture = $this->body($parts, true);
                $trim = $parts[0] instanceof Tag || $parts[count($parts) - 1] instanceof Tag;
            }
        } else {
            $value = $first->kind === Param::LITERAL ? Dialect::string($first->value) : self::trimmed($this->variable($first->value))->code;
        }

        $this->assigned($first->name, $scope, $tag->line);
        $name = $this->name($first->name, $tag->line);
        if ($scope === 'global') {
            ++$this->globals;
        } elseif ($scope === 'parent') {
            $this->notes[] = new Note(Note::SCOPE, $tag->line, sprintf('The scope \'parent\' of <cms:set %s> was dropped: in Twig a value is valid to the end of the request.', $first->name));
        }

        if (Dialect::isName($name)) {
            return [$capture !== null ? '{% set ' . $name . ' %}' . $capture . '{% endset %}' . ($trim ? '{% set ' . $name . ' = ' . $name . '|trim %}' : '') : '{% set ' . $name . ' = ' . $value . ' %}', Out::BLOCK];
        }
        // a name that Twig cannot write (a.b, my-var)
        $code = '';
        if ($capture !== null) {
            $value = $this->temp . ++$this->temps;
            $code = '{% set ' . $value . ' %}' . $capture . '{% endset %}';
            $value .= $trim ? '|trim' : '';
        }

        return [$code . '{% do set_var(' . Dialect::string($name) . ', ' . $value . ') %}', Out::BLOCK];
    }

    /**
     * @return array{string, int}
     */
    private function embedStatement(Tag $tag, bool $exact): array
    {
        $hoists = new Hoists();
        $call = $this->embed($tag, $hoists);

        return $call !== null ? [$hoists->code . '{{ ' . $call . ' }}', Out::PRINTED] : $this->generic($tag, $exact);
    }

    /** `embed('file.twig', name=value)`, or null where only the tag itself will do. */
    private function embed(Tag $tag, ?Hoists $hoists): ?string
    {
        // (the tag takes its first parameter as the file whatever its name: <cms:embed value='x.html' />)
        $first = $tag->params[0] ?? null;
        if ($first === null || $first->kind === Param::NONE || strtolower(trim($first->name ?? '')) === 'code') {
            return null; // <cms:embed code=… />
        }
        $legacy = $first->kind === Param::LITERAL ? $first->value : 'a file named at run time';
        if ($tag->hasContent()) {
            $this->notes[] = new Note(Note::EMBED, $tag->line, sprintf('<cms:embed> with content still embeds the legacy file (%s).', $legacy));

            return null;
        }
        $arguments = [];
        foreach (array_slice($tag->params, 1) as $param) {
            if ($param->name === null || !Dialect::isName($param->name) || $param->kind === Param::NONE) {
                $this->notes[] = new Note(Note::EMBED, $tag->line, sprintf('<cms:embed> with these parameters still embeds the legacy file (%s).', $legacy));

                return null;
            }
            $arguments[] = $param->name . '=' . ($param->kind === Param::LITERAL ? Dialect::string($param->value) : self::trimmed($this->value($param, $hoists))->operand());
        }

        if ($first->kind === Param::LITERAL) {
            $twin = $this->site->twin($first->value);
            if ($twin === null) {
                $this->notes[] = new Note(Note::EMBED, $tag->line, sprintf(
                    $this->site->isShared($first->value)
                        ? '"%s" and another legacy file share the name of their Twig version, and it is open which one that was made from: the legacy file is embedded.'
                        : '"%s" has no Twig version: it is embedded as the legacy file it is.',
                    $first->value,
                ));
            }
            $file = Dialect::string($twin ?? $first->value);
        } else {
            $file = $this->value($first, $hoists)->operand();
            $this->notes[] = new Note(Note::EMBED, $tag->line, 'The name of the embedded file is put together at run time: it names the legacy file, as before.');
        }

        return 'embed(' . implode(', ', [$file, ...$arguments]) . ')';
    }

    // ------------------------------------------------------------------ expressions

    /**
     * The parameters of a tag. Null if the function form cannot take them in this order (a parameter
     * without a name behind one with a name, or anything behind a name that needs the hash form).
     */
    private function arguments(Tag $tag, ?Hoists $hoists, bool $blockForm): ?string
    {
        $out = [];
        $hash = [];
        $named = false;
        foreach ($tag->params as $i => $param) {
            if ($param->kind === Param::NONE) {
                throw new NoTwigForm('has a parameter without a value');
            }
            if ($i === 0 && $param->kind === Param::VARIABLE && in_array($tag->name, self::NAME_TAGS, true)
                && !Dialect::isName($this->site->rename($param->value) ?? $param->value)) {
                throw new NoTwigForm(sprintf('takes the name of a variable, and "%s" cannot be written as a name in Twig', $param->value));
            }
            $value = $param->kind === Param::LITERAL ? self::constant($param->value) : $this->value($param, $hoists)->operand();

            if ($param->name !== null && !Dialect::isName($param->name)) {
                $hash[] = Dialect::string($param->name) . ': ' . $value;
                $named = true;

                continue;
            }
            if ($hash !== []) {
                if (!$blockForm) {
                    return null; // in a function call of Twig nothing may follow the hash
                }
                $out[] = '...{' . implode(', ', $hash) . '}';
                $hash = [];
            }
            if ($param->name === null) {
                if ($named && !$blockForm) {
                    return null;
                }
                $out[] = $value;
            } else {
                $named = true;
                $out[] = $param->name . '=' . $value;
            }
        }
        if ($hash !== []) {
            $out[] = '...{' . implode(', ', $hash) . '}';
        }

        return implode(', ', $out);
    }

    /** A constant parameter. (The bridge hands every constant to the tag as text: 10 and '10' are the same.) */
    private static function constant(string $value): string
    {
        return preg_match('/^(?:0|[1-9][0-9]{0,14})$/', $value) === 1 ? $value : Dialect::string($value);
    }

    private function value(Param $param, ?Hoists $hoists): Expr
    {
        return match ($param->kind) {
            Param::LITERAL => Expr::constant($param->value),
            Param::VARIABLE => $this->variable($param->value),
            Param::SPECIAL => $this->joined($param->parts, $hoists),
            default => throw new NoTwigForm('has a parameter without a value'),
        };
    }

    /**
     * Text with tags in it, as it stands in a parameter in double quotes.
     *
     * @param list<Tag|Text> $parts
     */
    private function joined(array $parts, ?Hoists $hoists): Expr
    {
        $pieces = [];
        foreach ($parts as $part) {
            if ($part instanceof Tag) {
                $piece = $this->expression($part, $hoists);
                // (<cms:show> drops the white space around its value)
                $pieces[] = $piece->kind === Expr::VARIABLE && count($parts) > 1 ? self::trimmed($piece) : $piece;
            } elseif ($part->text !== '') {
                $pieces[] = Expr::constant($part->text);
            }
        }
        if ($pieces === []) {
            return Expr::constant('');
        }
        if (count($pieces) === 1) {
            return $pieces[0];
        }

        return new Expr(implode(' ~ ', array_map(static fn(Expr $piece): string => $piece->operand(), $pieces)), Expr::JOINED, '', self::tidyEnd($pieces) && self::tidyEnd(array_reverse($pieces), true));
    }

    /**
     * Whether the first of the pieces cannot leave white space at that end of the whole. (A piece that is
     * empty leaves the end to the one behind it.)
     *
     * @param list<Expr> $pieces
     */
    private static function tidyEnd(array $pieces, bool $reversed = false): bool
    {
        foreach ($pieces as $piece) {
            if ($piece->kind === Expr::CONSTANT && $piece->text !== '') {
                $char = $piece->text[$reversed ? strlen($piece->text) - 1 : 0];

                return trim($char) !== '';
            }
            if (!$piece->tidy) {
                return false;
            }
        }

        return true;
    }

    /** A value without the white space at its ends: that is how a tag gets a parameter that is not a constant. */
    private static function trimmed(Expr $value): Expr
    {
        return $value->tidy || $value->kind === Expr::CONSTANT ? $value : new Expr(($value->kind === Expr::JOINED ? '(' . $value->code . ')' : $value->operand()) . '|trim', Expr::CALL, '', true);
    }

    /**
     * The same for what can be seen in the template.
     *
     * @param list<Tag|Text> $parts
     * @return list<Tag|Text>
     */
    private static function trimmedParts(array $parts): array
    {
        while (($parts[0] ?? null) instanceof Text) {
            $text = ltrim($parts[0]->text);
            if ($text !== '') {
                $parts[0] = $text === $parts[0]->text ? $parts[0] : new Text($text, false);

                break;
            }
            array_shift($parts);
        }
        while (($last = $parts[count($parts) - 1] ?? null) instanceof Text) {
            $text = rtrim($last->text);
            if ($text !== '') {
                $parts[count($parts) - 1] = new Text($text, $last->dropped);

                break;
            }
            array_pop($parts);
        }

        return array_values($parts);
    }

    /**
     * Runs a part of an expression whose variables are not put out: the parameters of a tag, a condition.
     *
     * @template T
     * @param \Closure(): T $write
     * @return T
     */
    private function aside(\Closure $write): mixed
    {
        $before = $this->printed;
        $this->printed = null;
        try {
            return $write();
        } finally {
            $this->printed = $before;
        }
    }

    /** A variable that is put out as part of an expression. */
    private function shown(Expr $value): Expr
    {
        if ($this->printed === null || $value->kind !== Expr::VARIABLE || $this->site->isMarkup($value->variable) || $this->site->isPlain($value->variable)) {
            return $value;
        }
        $this->printed[$value->variable] = $value->code;

        return $this->raw ? $value : new Expr($value->code . '|e', Expr::CALL, '', $value->tidy);
    }

    /** A tag where Twig expects an expression. */
    private function expression(Tag $tag, ?Hoists $hoists): Expr
    {
        $this->known($tag);
        $first = $tag->params[0] ?? null;
        if ($tag->name === 'show' && !$tag->hasContent() && count($tag->params) === 1 && $first !== null && $first->name === null && $first->kind !== Param::NONE) {
            return $this->shown($this->value($first, $hoists));
        }
        if ($tag->name === 'if') {
            return $this->ternary($tag, $hoists);
        }
        if ($tag->hasContent()) {
            return $this->captured($tag, $hoists);
        }
        if ($tag->name === 'embed') {
            $call = $this->aside(fn(): ?string => $this->embed($tag, $hoists));
            if ($call !== null) {
                return new Expr($call, Expr::CALL);
            }
        }
        $arguments = $this->aside(fn(): ?string => in_array($tag->name, self::CONDITION_TAGS, true) ? $this->condition($tag->params, null) : $this->arguments($tag, $hoists, false));
        if ($arguments === null) {
            return $this->captured($tag, $hoists);
        }

        return new Expr($this->dialect->function($tag->name) . '(' . $arguments . ')', Expr::CALL, '', in_array($tag->name, self::TIDY_TAGS, true));
    }

    /** `<cms:if a>x<cms:else />y</cms:if>` inside a parameter: `a ? 'x' : 'y'`. */
    private function ternary(Tag $if, ?Hoists $hoists): Expr
    {
        $sections = self::sections($if);
        if ($sections === null) {
            return $this->captured($if, $hoists);
        }
        $state = $this->state();
        try {
            $else = "''";
            $tidy = true;
            foreach (array_reverse($sections) as [$head, $nodes]) {
                // (nothing in a branch may be captured in advance: only one branch runs)
                $branch = $this->joined($nodes, null);
                $tidy = $tidy && $branch->tidy;
                $else = $head->name === 'else'
                    ? $branch->operand()
                    : $this->aside(fn(): string => $this->condition($head->params, null)) . ' ? ' . $branch->operand() . ' : ' . ($else === "''" || !str_contains($else, ' ? ') ? $else : '(' . $else . ')');
            }

            return new Expr($else, Expr::OTHER, '', $tidy);
        } catch (NoTwigForm) {
            $this->restore($state);

            return $this->captured($if, $hoists);
        }
    }

    /** The result of a tag with content, captured into a variable in front of the tag that needs it. */
    private function captured(Tag $tag, ?Hoists $hoists): Expr
    {
        if ($hoists === null) {
            throw new NoTwigForm(sprintf('uses <cms:%s> with content in a place that is evaluated later or more than once', $tag->name));
        }
        $name = $this->temp . ++$this->temps;
        // (white space counts in a parameter: this part is always written to give the same bytes)
        $out = new Out(true);
        $this->statement($tag, $out, true);
        $hoists->code .= '{% set ' . $name . ' %}' . $out->code() . '{% endset %}';

        return new Expr($name, Expr::CALL);
    }

    /**
     * The parameters of `if`, `else_if`, `while` and `not` as a Twig expression.
     *
     * @param list<Param> $terms
     */
    private function condition(array $terms, ?Hoists $hoists): string
    {
        $code = '';
        foreach ($terms as $term) {
            if ($term->kind === Param::NONE) {
                $code .= match ($term->op) {
                    '&&' => ' and ',
                    '||' => ' or ',
                    '(' => '(',
                    ')' => ')',
                    default => throw new NoTwigForm('has a condition the converter cannot read'),
                };

                continue;
            }
            $this->arrayInCondition($term->name);
            $this->arrayInCondition($term->kind === Param::VARIABLE ? $term->value : null);
            $value = match ($term->kind) {
                // (a constant stays text: next to a variable that does not exist, 0 and '0' are not the same)
                Param::LITERAL => Dialect::string($term->value),
                Param::VARIABLE => $this->variable($term->value)->operand(),
                // (`not` of Twig is true or false: next to a comparison the tag has to give its 0 or 1)
                default => $term->name === null ? $this->truth($term->parts, $hoists) : $this->joined($term->parts, $hoists)->operand(),
            };
            if ($term->name === null) {
                $code .= $value;

                continue;
            }
            $operator = self::COMPARISONS[$term->op ?? ''] ?? throw new NoTwigForm('has a condition the converter cannot read');
            $code .= $this->variable($term->name)->operand() . ' ' . $operator . ' ' . $value;
        }

        return $code === '' ? 'false' : $code;
    }

    private function arrayInCondition(?string $name): void
    {
        if ($name === null || !$this->site->isArray($name) || isset($this->arraysNoted[$name])) {
            return;
        }
        $this->arraysNoted[$name] = true;
        $this->notes[] = new Note(Note::INFO, $this->line, sprintf(
            '"%s" holds an array and stands in a condition. In the legacy notation an array counted as empty text there; in Twig an array with entries is true.',
            $name,
        ));
    }

    /**
     * A quoted value inside a condition. `"<cms:not x />"` is Twig's `not x`.
     *
     * @param list<Tag|Text> $parts
     */
    private function truth(array $parts, ?Hoists $hoists): string
    {
        $only = count($parts) === 1 ? $parts[0] : null;
        if ($only instanceof Tag && $only->name === 'not' && !$only->hasContent() && $this->dialect->isTag('not')) {
            $inner = $this->condition($only->params, $hoists);

            return count($only->params) === 1 && $only->params[0]->name === null && $only->params[0]->kind === Param::VARIABLE
                ? 'not ' . $inner
                : 'not (' . $inner . ')';
        }

        return $this->joined($parts, $hoists)->operand();
    }

    // ------------------------------------------------------------------ variables

    /** A variable that is read. */
    private function variable(string $name): Expr
    {
        foreach (array_keys($this->early) as $frame) {
            if (!isset($this->certain[$frame][$name])) {
                $this->early[$frame][$name] = true;
            }
        }
        $tidy = !$this->site->isSpaced($name);
        if (isset($this->outlived[$name])) {
            [$line, $tag] = $this->outlived[$name];
            unset($this->outlived[$name]);
            $this->notes[] = new Note(Note::SCOPE, $line, sprintf(
                '"%s" is set inside <cms:%s> and read behind it. In the legacy notation the value set inside was gone there; in Twig it is still set.',
                $name,
                $tag,
            ));
        }
        $written = $this->name($name, 0);
        if (Dialect::isName($written)) {
            return new Expr($written, Expr::VARIABLE, $name, $tidy);
        }
        // zoo.mammals.0: Twig reads a path the way Couch does
        $segments = explode('.', $written);
        $path = count($segments) > 1 && Dialect::isName($segments[0]);
        foreach (array_slice($segments, 1) as $segment) {
            $path = $path && (Dialect::isName($segment) || preg_match('/^(?:0|[1-9][0-9]*)$/', $segment) === 1);
        }

        return new Expr($path ? $written : 'var(' . Dialect::string($written) . ')', Expr::VARIABLE, $name, $tidy);
    }

    /** The name a variable has in the Twig files. */
    private function name(string $name, int $line): string
    {
        $new = $this->site->rename($name);
        if ($new === null) {
            return $name;
        }
        if (!isset($this->renamed[$name])) {
            $this->renamed[$name] = true;
            $this->notes[] = new Note(Note::RENAMED, $line, sprintf('"%s" is called "%s" now, in every converted file.', $name, $new));
        }

        return $new;
    }

    /**
     * Keeps track of what `<cms:set>` without a scope means inside a tag like `pages` or `repeat`: the value
     * is valid inside that tag only. Twig's `set` is valid to the end of the request, which the report
     * says wherever the template can tell the difference.
     */
    private function assigned(string $name, string $scope, int $line): void
    {
        if ($scope === 'parent') {
            unset($this->outlived[$name]);

            return;
        }
        $frame = array_key_last($this->frames);
        if ($scope === 'global' || $frame === null) {
            unset($this->outlived[$name]);
            $this->setIn[$name][] = 0;

            return;
        }
        [$current, $tag] = $this->open[$frame];
        $around = [0, ...array_map(static fn(array $open): int => $open[0], array_slice($this->open, 0, -1))];
        if (!isset($this->frames[$frame][$name]) && array_intersect($this->setIn[$name] ?? [], $around) !== []) {
            $this->notes[] = new Note(Note::SCOPE, $line, sprintf(
                '"%s" is set inside <cms:%s> and has a value from outside of it as well. In the legacy notation the value set inside was valid inside the tag only; in Twig it replaces the other one.',
                $name,
                $tag,
            ));
        }
        $this->setIn[$name][] = $current;
        if ($this->branches === 0) {
            $this->certain[$frame][$name] = true;
        }
        $this->frames[$frame][$name] ??= $line;
    }

    // ------------------------------------------------------------------ housekeeping

    private function known(Tag $tag): void
    {
        if (!$this->dialect->isTag($tag->name)) {
            throw new NoTwigForm('is not a tag of this site (an addon that is not enabled?), and a Twig file with an unknown tag does not run at all');
        }
    }

    /**
     * @return array{int, int, array<string, array{int, string}>, array<string, true>, int}
     */
    private function state(): array
    {
        return [count($this->notes), $this->temps, $this->outlived, $this->renamed, $this->globals];
    }

    /**
     * @param array{int, int, array<string, array{int, string}>, array<string, true>, int} $state
     */
    private function restore(array $state): void
    {
        array_splice($this->notes, $state[0]);
        [, $this->temps, $this->outlived, $this->renamed, $this->globals] = $state;
    }
}
