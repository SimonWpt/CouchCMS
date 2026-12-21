# Twig templates next to `<cms:…>` tags — design

Date: 2026-12-20 · Status: draft, waiting for approval

## Intent

Couch templates are hard to read and to format. Logic looks like HTML (`<cms:if>`), tags sit inside
HTML attributes (`src="<cms:thumbnail image width='350'/>"`) and inside the parameters of other tags
(`title="<cms:show k_page_foldertitle />"`), `<cms:else />` is a lone tag in the middle of an `if`, and
a value set inside a block is gone after the block unless `scope='global'` is added. Editors cannot
format such files, and the person writing them loses track as well.

The fork gets a second notation that does not have these problems: real Twig. The existing notation
stays valid, so existing sites, snippets and addons keep working unchanged.

## Goals

1. A template or snippet can be written in Twig (`.twig`). Every Couch tag, including those of addons
   and those registered by a site, is usable in it without per-tag work.
2. Old and new files can be mixed freely: a Twig file embeds a legacy snippet and the other way round,
   and variables arrive in both directions.
3. Variables behave like in PHP: what the author sets is valid from that line to the end of the
   request, however deeply nested, and across embedded snippets (like `include` in PHP).
4. `{{ … }}` escapes HTML by default. Values of HTML fields and the output of Couch tags pass through
   unescaped automatically; everything else needs `|raw`.
5. Custom PHP is a registered function, called in an expression: arguments in, return value out.
6. Twig files can be formatted and checked identically in VS Code, PhpStorm and Visual Studio 2026.
7. A command rewrites existing templates and snippets to Twig.

## Non-goals

- Replacing or removing the legacy parser, the `<cms:…>` notation or any tag implementation.
- Rewriting the admin panel's own templates (`couch/theme/`) in Twig.
- Bringing back `<cms:php>` or any other way to run PHP code written inside a template.
- Twig source from anywhere but files (no templates from the database, from field content or from
  request data).
- Moving field definitions out of templates into a schema file.

## Anti-goals (this would make it a failure even if it works)

- A look-alike: a notation that resembles Twig but is not Twig. The engine is `twig/twig`.
- A tag that has to be touched one by one to work in Twig.
- An existing site that behaves differently after the update without its files having been changed.
- A converted template that silently renders differently from its original (differences have to be
  reported by the converter or be visible escaping).

## Constraints

- PHP 8.5, Composer, PHPStan level 9 and php-cs-fixer for everything under `src/`; PHPUnit 12.
- `twig/twig` ^3.32 becomes a runtime dependency (the spike ran on 3.32.0).
- The legacy tree under `couch/` is PHP-4-style code with global objects (`$FUNCS`, `$CTX`, `$TAGS`,
  `$PAGE`). Changes there stay minimal and are covered by tests.
- Security: the fork removed `eval()` and `<cms:php>`. Twig must not reopen that door (see
  "Security").

## Approaches

Three ways were considered.

1. **Own reader in front of the legacy engine.** A new lexer for a brace notation that produces the
   legacy node tree. Smallest dependency, but it is a Twig look-alike: every missing feature (filters,
   `~`, whitespace control, inheritance, macros) is a later "why does this not work", and escaping,
   expressions and error positions would have to be written by us.
2. **Real Twig as reader and compiler, bridged to the Couch tags** — chosen. Twig parses and compiles;
   a Couch tag in a Twig file is compiled into the construction of the same node tree the legacy
   parser builds, and the unchanged tag implementation runs on it. Escaping, expressions, filters,
   inheritance and error messages with line numbers come with Twig, and editors understand the files.
   The price: at a few points a file does not behave like textbook Twig (variables, see below), which
   has to be documented.
3. **A new engine in `src/`** that replaces the legacy parser. Rejected: every tag and addon depends on
   the legacy node tree; it would be a rewrite with no gain for the template author.

Approach 2 was chosen by the owner ("better to use Twig than to rebuild it") after a throwaway spike
showed that the bridge is general.

### What the spike showed

A 383-line bridge, not part of the repository, ran these cases against a test installation, each in
the legacy notation and in Twig:

| Case | Result |
|---|---|
| `pages` loop with fields, `thumbnail`, `show_repeatable`, `paginator` | same output apart from the intended escaping |
| `if` / `else` (Twig's own) | works |
| `set` in a snippet embedded inside a loop | value still there after the loop (lost in the legacy notation) |
| field definitions: `template`, `editable` group, `repeatable`, `folder`, `config_list_view` | identical rows in the database (apart from whitespace in the group's default value) |
| form with validation (GET, invalid POST, valid POST) | same apart from escaping |
| escaping | text field escaped, richtext raw, textarea raw only with `\|raw` |
| mixing | Twig embeds a legacy snippet and vice versa, variables arrive both ways |
| `func`/`call`, `capture`, `repeat`, Twig's `for`, filters | work |
| speed, list of 200 pages | 47–49 ms (Twig, compiled cache) vs 51–52 ms (legacy), identical output |

Not covered by the spike: the remaining tags one by one, in particular addons that rewrite the
parameters of their child tags (mosaic, bootstrap-grid, relation), and editors.

## Design

### Notation

Exactly two forms, so that a block is recognisable without knowing the tag:

```twig
{% pages masterpage='news.php' folder=foldername limit=6 paginate=1 %}   {# has content: always closed #}
  <a href="{{ k_page_link }}">{{ k_page_title }}</a>
  {% if image %}
    <img src="{{ thumbnail(image, width=350, height=350) }}" alt="{{ title }}">
  {% else %}
    <img src="{{ k_site_link }}assets/img/default.svg" alt="{{ title }}">
  {% endif %}
  {{ paginator(prev_text='«', next_text='»') }}                         {# no content: a function #}
{% endpages %}
```

- `{% name params %} … {% endname %}`: a Couch tag with content.
- `{{ name(params) }}`: a Couch tag without content. The same tag may be used in both forms
  (`editable` as a group with content, or as a single field).
- Parameters are `name=expression` or a bare expression (positional), like the legacy notation;
  commas between the parameters of a block tag are optional.
- Conditions, loops over arrays, string operations, filters, comments, whitespace control,
  `verbatim` (for `{{ }}` of JavaScript frameworks), macros, `extends`/`block`: Twig's own.

### How a Couch tag runs (the bridge)

- Unknown tag and function names are resolved through Twig's undefined-tag and undefined-function
  callbacks against the Couch tag registry (`$TAGS` methods and `$FUNCS->tags`). A new or
  site-registered tag is therefore available without registration on the Twig side.
- The compiled template builds, at the place of the tag, a legacy `KNode` (type code, name,
  attributes, children) and calls its `get_HTML()`. Scope handling, parameter resolution, events
  (`alter_tag_<name>_execute`, `tag_<name>_executed`) and the tag call are the legacy code path.
- Parameters become legacy attributes: a constant is a literal; a bare variable name is handed over
  as a variable (tags such as `incr` or `each` need the name, not the value); any other expression is
  a "special" attribute whose value is computed lazily when the tag resolves it — the mechanism the
  legacy parser uses for `attr="<cms:show x />"`. Lazy evaluation matters: a parameter of a child tag
  may only be defined once the parent loop is running.
- Content between Couch tags becomes a child node whose `get_HTML()` runs the compiled piece of Twig.
  Direct child tags (block form or `{{ name(…) }}`) become real child nodes with name and attributes,
  so tags that inspect or rewrite their children (`repeatable`, `config_list_view`, `mosaic`,
  `bootstrap-grid`, `if`-family replacements) see what they expect.

### Tags that store their content

`config_list_view` and `config_form_view` (with `field`, `script`, `style`, `html`, `persist` and a
`header` made of tags) store their child nodes serialized in the templates table; the admin panel
unserializes them (only `KNode` is allowed) and runs them in a later request. A compiled piece of
Twig or a lazily evaluated parameter cannot be stored that way.

- Inside these tags the bridge hands over nodes that can be stored: instead of a closure, a plain
  `KNode` that names the Twig file and the part of it to run (a stable identifier generated at
  compile time). Running such a node loads the compiled template and runs that part, with the Couch
  context of the moment and no Twig-local variables. The same applies to parameters that are not
  constants or bare variable names.
- The admin panel can therefore run them without further changes, as long as the Twig file still
  exists; a missing or changed file gives the message "open the template as super-admin to refresh
  its configuration", which is what re-stores the nodes.
- The builder inventories every tag that keeps nodes beyond the request (core and shipped addons) and
  covers each in the corpus. `func`/`call` keep nodes only within the request and need no rule.
  *(Author's call: these tags must work in Twig files in stage 1; forbidding Twig inside them was the
  alternative.)*

### Variables

- **Reading**: Twig's own variables first (loop variable of `for`, macro arguments), then the Couch
  context, innermost scope first. Variables a tag provides inside its block (`k_page_title`, the fields
  of the listed page, `k_count`) therefore win inside that block and are gone after it.
- **Writing**: `{% set x = … %}` writes to the root scope of the request. No `scope` parameter exists
  in Twig files. `{% set x %}…{% endset %}` captures into the same place.
- **Writing a name an enclosing block provides** (`{% set image = image ?: fallback %}` inside
  `{% pages %}`): the value is written to the root scope and also replaces the value in the scope that
  currently provides the name. Reading after writing therefore always returns what was written, as in
  PHP; the tag sets its own value again on its next iteration, and after the block the root value (the
  last one written) remains. *(Author's call; follows from "like PHP".)*
- **Snippets** share these variables with the embedding template, like `include` in PHP.
- Dotted names (`a.b.c`) keep working as array access.
- A name with a hyphen is not valid in Twig (`news-filename` is a subtraction, which no check can
  detect). Field names may contain hyphens, and so may variables set by legacy files or addons.
  Such a name is read with `{{ var('news-filename') }}` and written with
  `{% do set_var('news-filename', value) %}`; both follow the rules above. The converter renames a
  hyphenated variable (`news_filename`) only if every file that sets or reads it is converted in the
  same run, and reports the renaming; in all other cases, and for field names, it emits `var()` /
  `set_var()`. *(Author's call.)*
- `is defined` asks both places.
- Legacy files keep their rules: `cms:set` in a legacy snippet writes to the nearest scope as before.

### Escaping

- Autoescape `html` is on for all `.twig` files.
- Unescaped automatically:
  - the output of a Couch tag, in both forms, wherever it ends up (also after `{% set x = tag(…) %}`);
  - the value of a field whose type holds HTML (`richtext`, `nicedit`). This is recorded where a page
    puts its fields into the context (`KWebpage::set_context`), per variable and scope, not by name
    lookup as in the spike;
  - core variables that are documented to hold markup. The builder inventories them (known from the
    spike: the items of `k_error`; candidates: `k_search_excerpt`, `k_search_title`, `k_content`) and
    marks them at the place they are set. A public way to mark a variable as markup exists for addons.
- Everything else is escaped: text fields, titles, textarea fields (also with `no_xss_check`), request
  data, anything the author sets from such values. `|raw` is the explicit way out.
- **Existing entities are not encoded a second time.** Couch stores text that went through its input
  filter with entities already in place (`Tom &amp; Jerry`; `$_GET` is treated the same way at
  startup), next to values that were never filtered. The `html` escaper of the environment is
  therefore replaced by one that encodes `<`, `>`, `"`, `'` and a bare `&`, and leaves a well-formed
  entity alone (`htmlspecialchars` with `double_encode` off). The result can never contain markup; the
  one thing lost is showing the literal text `&amp;` from a value that was stored unfiltered.
  *(Author's call.)* Corpus assertions are written against this rule.
- Values handed to a tag as parameters are never escaped (the tag receives what the legacy notation
  would hand over).

### Names that exist in both worlds

In a Twig file `set`, `if`, `for`, `extends`, `block`, `embed` (tag), `include`, `date`, `trim`,
`number_format`, `nl2br` have Twig's meaning, with these adjustments:

- `set` writes to the Couch context (see Variables).
- `{{ embed('fe/head.twig') }}` / `{{ embed('fe/old.html') }}` is the Couch embed as a function: a
  `.twig` file is rendered by Twig, anything else by the legacy parser. Twig's `include` behaves the
  same for Couch variables, because they do not live in Twig's context.
- Every Couch tag is additionally reachable with the prefix `cms_` (`{{ cms_date(k_page_date,
  format='d.m.Y') }}`, `{% cms_extends … %}`), so a colliding tag stays usable and the converter can
  keep behaviour exactly. Authors writing new templates use Twig's own (`{{ k_page_date|date('d.m.Y') }}`).

### Custom PHP

```php
// couch/addons/kfunctions.php
$FUNCS->register_function('kurztext', fn (string $html, int $len): string => mb_substr(strip_tags($html), 0, $len));
```

```twig
{% set teaser = kurztext(text, 120) %}
```

- Arguments are the evaluated values (positional and named), the return value is the result. A
  returned string is escaped on output unless the function is registered as returning markup.
- Registering a name that Twig or a Couch tag already uses is an error at registration.

### Files and entry point

- A file is Twig if its name ends in `.twig`. All Twig files live below the snippets directory
  (`couch/snippets/` or `K_SNIPPETS_DIR`), which is the only loader root. Paths are confined to it.
- The page file stays a PHP file in the web root, because it is what registers the template and what
  the web server runs:

  ```php
  <?php require_once('couch/cms.php'); COUCH::render('pages/news.twig');
  ```

  `COUCH::render()` hands the request to the unchanged `COUCH::invoke()` flow (canonical URL check,
  page cache, events) with the Twig file as the template source.
- A legacy file can hand a part over with `<cms:twig 'fe/part.twig' />`.
- Compiled templates are cached in `storage/cache/twig/` with reload on change.
- `.twig` is denied by the root `.htaccess` and the Nginx example, in addition to the existing rule
  for the snippets directory.

### Errors

- A Twig syntax or runtime error names file and line. A super-admin sees the message on the page;
  everyone else gets the fork's generic error page, and the message goes to the log.
- Errors raised by tags (`die('ERROR: …')`) behave as today.

### Security

- Twig source comes from files below the snippets directory only. `template_from_string` and the
  string loader are not enabled. Field content, request data and database values are never parsed as
  Twig, including values that contain `{{`.
- The following Twig features stay off or are removed from the environment: `source()` outside the
  loader root (the loader already confines it), the `sandbox` tag is not needed. `constant()` and
  attribute access on objects are reviewed by the builder against what the Couch context can hold;
  objects from the Couch context are not exposed to Twig unless a test shows a need.
- Arrow functions in `map`/`filter`/`reduce`/`sort` are Twig's own closures; string callables are
  rejected by Twig itself.

### Tooling

- `bin/couch template:lint [path…]`: parses Twig files with the real environment (so unknown tags,
  missing `end…`, collisions are reported with file and line) without rendering. Exit code for CI.
- **Formatting uses djLint**, not a formatter of our own. A check during design showed that djLint
  1.54 with `custom_blocks` indents Couch block tags correctly and leaves expressions alone.
  `bin/couch template:format-config` writes a `.djlintrc` whose `custom_blocks` list is generated
  from the tag registry (all tags, including those of enabled addons and the site), with the indent
  settings of the project.
- Editor setup is documented for the three editors: VS Code (djLint extension, format on save),
  PhpStorm (file watcher or external tool, plus the built-in Twig highlighting), Visual Studio 2026
  (external tool; highlighting as far as the editor offers it). The builder verifies what can be
  verified without the editors and marks the rest as untested in the documentation.

### Converter

`bin/couch template:convert <file|dir> [--write]`

- Reads legacy files with the legacy parser and prints Twig from the node tree. Without `--write` it
  shows the result and the report and changes nothing.
- With `--write`:
  - a snippet gets a `.twig` file next to it; **the legacy snippet stays where it is, unchanged**, so
    unconverted files and embed names built at run time keep working;
  - a page file's content goes to a `.twig` file in the snippets directory and the page file is
    replaced by the PHP stub; the original page file is copied to `storage/template-backup/` first
    (not into the web root, where it would be served as source);
  - an `embed` in a converted file points to the `.twig` version if one exists or is created in the
    same run, otherwise to the legacy snippet; an embed name built at run time is kept and reported.
- Legacy snippets that have a `.twig` twin and are no longer referenced by any file are listed in the
  report; deleting them is the owner's step. *(Author's call.)*
- **Whitespace**: the legacy parser removes the line break after every tag, Twig only after `%}` and
  `#}`. By default the converter writes readable Twig, and the output is the same after collapsing
  whitespace, which is what matters for HTML. `--exact` adds whitespace control so that the output is
  byte-identical; it is meant for mail bodies, feeds, CSV and JSON, and the converter recommends it in
  the report for files that are not HTML (no `<html`, `<div`, `<p` … in the file) or that contain
  `<pre>` / `<textarea>`. *(Author's call.)*
- Mapping: `cms:if`/`else_if`/`else` → Twig `if`; `cms:show x` → `{{ x }}`, with `|raw` wherever the
  converter cannot tell that the value is escaped-safe or markup; `cms:set` → `set` (a `scope`
  parameter is dropped and reported); `cms:embed` → `embed()`; tags inside parameters → expressions
  (`'a' ~ thumbnail(…)`); colliding tags → `cms_<name>`; everything else → block or function form.
- The report lists, per file: renamed variables, dropped `scope` parameters (behaviour may differ if a
  template relied on a value being lost), places where `|raw` was added, and constructs it could not
  convert (left as `{{ embed code=… }}`-style escape hatch or as a TODO comment, never dropped).
- Order of work on a site: snippets first, page files last; mixing makes a partial conversion valid.

## Stages

Each stage is mergeable on its own.

1. **Engine**: dependency, bridge, variables, escaping with markup tracking, `register_function`,
   `cms_` aliases, `COUCH::render()`, `<cms:twig>`, cache, errors, security settings, `template:lint`,
   web server rules. Documentation of the notation.
2. **Converter**: `template:convert` with report.
3. **Formatting and editors**: `template:format-config`, editor documentation.

## Verification

- **Equivalence corpus** (stage 1): a set of template pairs (legacy and Twig) rendered against a test
  installation with asserted equal output, covering at least the spike's cases, every core tag that
  takes content, every tag that inspects child tags, and the addons shipped with the fork (extended
  users/comments/folders, routes, repeatable, secure file, cart, mosaic, bootstrap-grid, relation).
  Differences caused by escaping are asserted explicitly, not ignored.
- **Scope and escaping rules** as unit tests on the bridge.
- **What "same output" means**: equal after collapsing every run of whitespace to one space, for HTML.
  For the whitespace-sensitive files of the corpus (a mail body, a CSV export, a JSON feed, a `<pre>`
  block) and for everything converted with `--exact`: byte-identical.
- **Converter round trip** (stage 2): every legacy file of the corpus is converted and must render
  like its original (modulo asserted escaping); the fork's own test templates are converted in CI.
- **Formatter** (stage 3): formatting the HTML files of the corpus with the generated `.djlintrc` must
  not change the output after collapsing whitespace, and formatting twice must be stable. Files
  converted with `--exact` are excluded from formatting by the generated configuration.
- Existing suite stays green: PHPUnit, PHPStan level 9, php-cs-fixer.

## Left to the builder

- Class layout and names in `src/Template/Twig/`; how the legacy `KNode` subclass for Twig chunks is
  loaded and typed for PHPStan.
- Whether the equivalence corpus runs inside PHPUnit (booting the legacy engine against a temporary
  SQLite installation) or as an integration script; it must run in the same command as the suite.
- The exact list of core variables holding markup, and the name of the public call to mark one.
- Parsing details of block-tag parameters (optional commas, parameter names that are Twig operator
  words); a name that cannot be written bare must be reported by `template:lint` with a way to write it.
- Handling of `{% set %}` inside a Couch `func` body (proposal: same root scope; Twig macros are the
  way to get local variables).
- djLint settings beyond `custom_blocks`, and how the generated file is kept current.

## Known risks

- Storing nodes for the admin panel (see "Tags that store their content") was found in review, not in
  the spike; the reference mechanism is unproven and is the first thing stage 1 should build.
- Addons that rewrite child parameters were not run in the spike. If one needs literal child
  attributes where Twig hands over lazy ones, the bridge needs a rule for it; the corpus finds this.
- Marking markup per variable and scope touches `KContext`; a mistake there either escapes richtext
  (visible) or lets text through unescaped (not visible). The escaping tests have to cover both.
- Twig's own `include`, `for` and macros keep Twig's rules for Twig-local variables. The
  documentation has to state plainly which variables live where.

### Found while building stage 1

- The reference mechanism for stored content holds: the admin panel needed no change. A function for
  a conditional field (`func` with `_into`) is a third storing tag. Because the admin panel translates
  such a function to JavaScript from the parameter list of `if`, a simple condition inside it
  (comparisons joined by `and` / `or`) is stored in the legacy shape; anything else runs on the server
  only, as a legacy condition made of tags does.
- Parent tags that rewrite the parameters of their children (a group, a grid row, the globals, a
  mosaic) work when the children stand directly inside them. The bridge keeps rewritten parameters
  instead of building them again. The rule "direct children" is documented.
- `break` / `continue` are noticed by `each` only behind a child that is a tag. A stretch of Twig
  between Couch tags therefore counts as one, and stops itself once the signal is set.
- The legacy parser drops the line break behind every tag, Twig only behind `{% … %}`. Twig has no
  switch for "exactly one line break", so the converter (stage 2) cannot always keep white space
  byte for byte with `-}}` alone; it has to join lines where that matters.
- Twig filters see stored entities (`&amp;`), because Couch stores filtered text that way.

### Found while building stage 2

- White space can be kept after all. Where nothing but the dropped line break stands between an
  output and what follows, `-}}` removes exactly that; where indentation follows, a line break in the
  page is next to white space anyway, and `--exact` writes `{{ … }}{##}` (Twig drops the line break
  behind a comment). The default output is therefore exact in most places, not only "the same after
  collapsing".
- `|raw` and field knowledge: the converter reads every legacy template of the site, not only the
  files of the run, to learn which fields are `richtext` / `nicedit`. A name that the templates also
  use for a variable of their own is not trusted. Titles and text fields can hold HTML that an admin
  typed, so they get `|raw`; `--no-raw` is the switch for sites that want escaping instead. *(Author's
  call: the option is not in the design above.)*
- A dropped `'global'` changes nothing and is counted, not listed. What is listed is where a template
  can tell the difference between the two rules for `set`: a variable read behind the tag it was set
  in, or set inside a tag while it has a value from outside.
- Real sites write `<cms:embed value='x.html' />`: the tag takes its first parameter as the file
  whatever its name. The converter does the same.
- A tag with content inside a parameter (a loop) is captured into a variable in front of the tag. In
  `else_if` that must not happen before it is its turn, so the chain continues inside `{% else %}`;
  in the condition of `while` it cannot be done and the tag is kept as legacy code.
- A constant in a condition stays text (`a == '0'`): next to a variable that does not exist, PHP
  compares `0` and `'0'` differently, and the legacy evaluator compared text.
- What a tag returns is handed to Twig as HTML only if it holds a character escaping would change.
  Before, `{% if add(1, 2) > 2 %}` compared an object with a number and was always false.
- The legacy parser did not count the line break it drops behind a tag: line numbers in its error
  messages were too low. Fixed, since the report of the converter names lines.
- The converter checks its own result: a file Twig does not accept is not written.
