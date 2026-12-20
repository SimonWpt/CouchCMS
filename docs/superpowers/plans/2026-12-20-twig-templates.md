# Twig templates — implementation plan

Design: [`../specs/2026-12-20-twig-templates-design.md`](../specs/2026-12-20-twig-templates-design.md) (approved 2026-12-20).
This plan says in which order to build it, which files are touched, and how each step is proven.

## How to work

- Three stages, one branch and one pull request each: `feature/twig-engine`, `feature/twig-convert`,
  `feature/twig-format`. A stage is merged before the next one starts.
- Every task ends with its tests green and with `composer test`, `composer phpstan` and
  `composer cs:check` clean. No task is "done" on a manual check alone.
- Tests first where the behaviour is a rule from the design (variables, escaping, stored nodes): write
  the failing test, then the code.
- New code lives in `src/Template/Twig/` (PSR-4, PHPStan level 9). Changes in `couch/` are kept to the
  places named below; each is covered by a test in the same task.
- Commits, pushes and pull requests happen when the owner asks for them.

## What the spike established (Twig 3.32)

The spike code is gone on purpose; these are the facts worth keeping.

- Unknown names reach us through `Environment::registerUndefinedTokenParserCallback()` and
  `registerUndefinedFunctionCallback()`. Returning `false` keeps Twig's "unknown tag/function" error.
- A `TwigFunction` with the option `node_class` lets our `FunctionExpression` subclass emit its own
  PHP, so the function form does not evaluate its arguments eagerly.
- In a block tag, `name=value` parses as `Twig\Node\Expression\Binary\SetBinary` (left: the name).
  Function arguments arrive as an `ArrayExpression`; a named argument has a `ConstantExpression` key.
- Variable reads are `Twig\Node\Expression\Variable\ContextVariable`. A node visitor replaces them.
  `?:` and `??` create copies flagged `always_defined` or with the defined-test enabled; these copies
  must go through the Couch lookup as well (the spike got this wrong first).
- Nodes that produce output carry `#[YieldReady]`. A piece of template compiled into a closure is a
  generator: `function () use (&$context, $macros, $blocks) { …; yield ''; }`.
- A Couch tag is run by building a real `KNode` (`K_NODE_TYPE_CODE`, name, attributes, children) and
  calling `get_HTML()`. Attributes: constant → `K_VAL_TYPE_LITERAL`; bare variable name →
  `K_VAL_TYPE_VARIABLE` with the name; anything else → `K_VAL_TYPE_SPECIAL` with an object whose
  `get_HTML()` evaluates the expression (the legacy mechanism for `attr="<cms:show x />"`).
- Legacy `embed` without content does not open a scope; block tags do (list in `KContext::$support_scope`).
- Names present on both sides: tags `set`, `embed`, `if`, `extends`, `block`; function `date`;
  filters `date`, `trim`, `number_format`, `nl2br`.
- 249 tags are registered in a default installation with all shipped addons.

---

## Stage 1 — engine (`feature/twig-engine`)

### 1.1 Dependency

- `composer require twig/twig:^3.32`. `INSTALL.md` already tells users to run Composer; add Twig to the
  list of what it brings.
- Done when: `composer install` works from a clean checkout, the existing suite is green.

### 1.2 Test site harness

Nothing in the suite renders a template through the legacy engine today. Everything below needs that.

- `tests/Support/TestSite.php`: creates a site in a temporary directory (links or copies `couch/`,
  `src/`, `vendor/`, writes `couch/config.php`, runs `bin/couch install` the way
  `MigrationAndCliTest` runs the CLI), starts PHP's built-in server on a free loopback port with
  `proc_open`, and offers: `get()`, `post()`, `loginAsAdmin()`, `writeFile()` (page file, legacy
  snippet, Twig file), `visitAsAdmin()` (twice: Couch persists some things on the second visit),
  `db()` (read-only PDO), `phpErrors()` (server log since the last call), `stop()`.
- `tests/Support/EquivalenceCase.php`: given a legacy snippet and a Twig file, renders both through one
  page file and returns both outputs. Comparison helpers: `assertSameHtml()` (collapses whitespace) and
  `assertSameBytes()`.
- One site per test class (`setUpBeforeClass`), not per test: installation takes seconds.
- Done when: a test renders `<cms:show k_site_link />` through the harness and asserts the PHP log is
  empty. The harness tests are in a new suite `Twig` in `phpunit.xml`, part of `composer test`.

### 1.3 Minimal bridge

- `couch/twig-bridge.php` (legacy tree, global classes, loaded from `couch/header.php` after the
  parser): `KTwigChunk extends KNode` (text node whose `get_HTML()` runs a compiled piece of Twig),
  `KTwigExpr` (lazy parameter). Add the file to `scanFiles` in `phpstan.neon`.
- `src/Template/Twig/`:
  - `EnvironmentFactory`: loader, options, extension, callbacks. One environment per request.
  - `TagTokenParser`, `TagNode`, `TagFunctionExpression`, `NodeCompiler`: as described above.
    Direct child tags (block form, or a print node holding a tag function) become child `KNode`s;
    everything else between them is collected into chunks.
  - `Runtime`: the static entry points the compiled templates call (`node()`, `attr()`, `chunk()`,
    `run()`).
- Entry for the tests: the legacy tag `<cms:twig 'file.twig' />` (final form in 1.9).
- Tests (corpus, in `tests/Twig/corpus/`): the spike's cases 1, 2, 4 and the mixing case, without
  asserting escaping yet (autoescape still off in this task).
- Done when: those cases are equal to their legacy twins and the PHP log is empty.

### 1.4 Stored nodes — the unproven part, built early

`config_list_view` / `config_form_view` store child nodes in the templates table; the admin panel
unserializes them (`allowed_classes: KNode`) and runs them in a later request
(`couch/tags.php` ~5085 and ~5173, `couch/edit-pages.php:35` and `:498`).

- Proposed mechanism: inside a storing tag, a chunk or lazy parameter is not a closure but a
  **synthetic Twig block** (`_couch_part_<n>`, registered with the parser at parse time). The node
  handed to the tag is a plain `KNode` for a new core tag `twig_part` with two literal attributes:
  template name and block name. Its handler loads the template and renders that block with an empty
  Twig context. Plain `KNode`s with literal attributes survive serialization.
- The set of storing tags is a list the bridge reads at compile time (`config_list_view`,
  `config_form_view` to start with; addons can add to it). First step of this task: inventory which
  tags keep nodes beyond the request, in core and in every shipped addon, and record the result in
  the task's test file.
- `twig_part` is registered in core so that it exists in admin requests. When the template or block
  is missing it returns the message from the design ("open the template as super-admin…").
- Tests: a Twig template with `{% config_list_view %}` containing `{% field 'k_page_title' header='Titel' %}custom {{ k_page_title }}{% endfield %}`
  and a `header` built from an expression; assert the admin list of that template shows the custom
  cell for existing pages, in a request after the one that stored it; assert the stored value
  unserializes with `allowed_classes: KNode` only. Same for `config_form_view` with `field`, `script`,
  `style`, `html`.
- **Stop condition**: if this cannot be made to work without changing how the admin panel loads its
  configuration, stop and report with the alternatives (admin panel resolves references itself;
  Twig content forbidden inside these tags and reported by `template:lint`). Do not continue with 1.5.

### 1.5 Variables

- `KContext` (`couch/parser/parser.php`): one new method for the Twig `set` rule — write to the root
  scope and, if an enclosing scope currently provides the name, replace it there too. Unit tests in
  `tests/Unit/Parser/` (the existing characterization test shows how to load the class).
- `src/Template/Twig/`: `VariableVisitor` + `CouchVariable` (read: Twig context first, then
  `KContext`, including the `always_defined` and defined-test copies), `SetTokenParser` + `SetNode`
  (both forms of `set`), functions `var()` and `set_var()`.
- Tests (unit on `KContext`; corpus for the rest): value set inside `{% pages %}` survives the block;
  set inside an embedded Twig snippet inside a loop survives; set of a name the loop provides is read
  back inside the loop, is replaced on the next iteration, and the last value remains afterwards;
  dotted names; `is defined` for a Couch variable and for a Twig loop variable; `var('a-b')` /
  `set_var('a-b', …)`; a legacy snippet embedded from Twig still uses the legacy rule for its own
  `cms:set`; `{% set %}` inside a Couch `func` body (root scope).

### 1.6 Escaping

- Turn autoescape `html` on.
- `HtmlEscaper`: replaces the `html` strategy (`EscaperRuntime::setEscaper`) with
  `htmlspecialchars(…, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', double_encode: false)`.
- Markup tracking in `KContext`: a per-scope set of names that hold markup, a public method to mark a
  name, and the flag travelling with `set` (a Twig `Markup` value written by `set` marks the name;
  a plain value clears it). `CouchVariable` returns a `Markup` object for a marked name.
- `KWebpage::set_context()` (`couch/page.php` ~1805) marks the names of `richtext` and `nicedit`
  fields. Inventory the core variables that hold markup by reading where each `k_*` variable is set;
  mark them where they are set. Known: the items of `k_error`. Record the inventory in the test file.
- The output of a Couch tag is `Markup` in both forms, also when assigned.
- Tests, both directions, because one direction is invisible when it fails: a text field containing
  `<b>` and `<script>` comes out encoded; `Tom &amp; Jerry` (stored filtered) comes out once-encoded;
  a value from `$_GET` with markup comes out as text; richtext comes out raw; textarea with
  `no_xss_check` comes out encoded, raw with `|raw`; `{% set t = k_page_title %}{{ t }}` encoded;
  `{% set r = richtextfield %}{{ r }}` raw; `{% set g = gpc('q') %}{{ g }}` not double-encoded;
  `k_error` items raw; a parameter handed to a tag is not encoded.
- Update the corpus cases of 1.3 to assert the escaping differences explicitly.

### 1.7 Names on both sides, `embed`, `cms_` prefix

- `embed()` as a function: `.twig` → rendered by the environment with the current Twig context;
  anything else → the legacy `embed` tag. Named arguments are set as variables first, as the legacy
  tag does.
- Every Couch tag is also reachable as `cms_<name>` in both forms (resolved in the undefined
  callbacks by stripping the prefix).
- In Twig files `if`, `for`, `extends`, `block`, `include`, `date` are Twig's.
- Tests: `{{ cms_date(k_page_date, format='d.m.Y') }}` equals legacy `cms:date`; `{% cms_extends %}`
  with `{% cms_block %}` equals the legacy pair; Twig `include` of a snippet sees and sets Couch
  variables; a template using Twig `extends`/`block` with Couch tags inside the blocks renders.

### 1.8 Custom PHP functions

- `KFuncs::register_function( $name, callable $fn, $is_markup=0 )` (`couch/functions.php`, next to
  `register_tag`). Registration fails with a clear error for a name used by Twig or by a Couch tag.
  Exposed to Twig as a normal function; positional and named arguments are passed through.
- Tests: call with positional and named arguments, result used in `set` and printed (encoded;
  raw when registered as markup); the two registration errors.

### 1.9 Files, entry point, cache

- Loader root: the snippets directory (`K_SNIPPETS_DIR` or `couch/snippets/`), nothing else. Names are
  confined with the existing `CouchCMS\Security\PathGuard`.
- `COUCH::render( $twig_file )` in `couch/cms.php`: makes the Twig file the template source of the
  unchanged `invoke()` flow. `<cms:twig 'file.twig' />` stays as the way to hand over from a legacy file.
- Compiled templates in `storage/cache/twig/`, `auto_reload` on. Check that the directory is created
  with the fork's permissions and is covered by the existing "deny" rules.
- Web server: deny `*.twig` in the root `.htaccess` and in `deploy/nginx-couchcms.conf.example`;
  extend `tests/Security/WebServerConfigTest.php`, which checks those rules.
- Tests: a page file consisting of the one-line stub renders, registers its template and fields as
  super-admin (rows equal to the legacy twin — the spike's case 3), works with the page cache on, and
  redirects to the canonical URL like a legacy page; `../` and absolute names are refused.

### 1.10 Errors

- Twig syntax and runtime errors: message with file and line for a super-admin; the fork's generic
  error page and a log entry for everyone else. No template source in the response for visitors.
- Tests: both audiences, for a syntax error and for an unknown tag.

### 1.11 Security settings

- No string loader, no `template_from_string`. Review `constant()`, `source()` and attribute access
  on objects against what the Couch context can hold; remove or restrict what a test cannot justify,
  and say in the pull request what was decided.
- Tests in `tests/Security/`: a field value, a query-string value and a comment containing
  `{{ 7*7 }}` and `{% include … %}` are shown as text in a Twig page; `source()` cannot read outside
  the snippets directory; `.twig` files are not served.

### 1.12 `bin/couch template:lint`

- Boots the site's environment (tags of enabled addons and of `kfunctions.php` included), parses the
  given files or all `.twig` files below the snippets directory without rendering, prints
  `file:line: message`, exits non-zero on findings. Reports parameter names that cannot be written
  bare, with the way to write them.
- Tests: through the CLI runner of `MigrationAndCliTest`: clean file, syntax error, unknown tag,
  missing `end…`.

### 1.13 Corpus breadth

- A coverage list (`tests/Twig/corpus/coverage.php`): every registered tag with one of *covered*
  (names the case), *same code path as* (names the tag), or *excluded* (with the reason). A test
  fails when a registered tag is missing from the list, so new tags cannot slip through.
- Cases required by the design: every core tag that takes content; every tag that inspects or rewrites
  child tags; the shipped addons (extended users/comments/folders, routes, repeatable, secure file,
  cart, mosaic, bootstrap-grid, relation); the whitespace-sensitive group (mail body, CSV, JSON feed,
  `<pre>`), compared byte for byte.
- If an addon needs literal child attributes where the bridge hands over lazy ones, add the rule to the
  bridge and a line to the design's "Known risks"; if the rule is not obvious, stop and report.

### 1.14 Documentation and wrap-up

- `docs/templates-twig.md`: the notation with the news-list example, variables (which live where,
  stated plainly), escaping, names on both sides, `register_function`, files and entry point, mixing
  with legacy files, errors, what is not Twig-standard.
- `README.md` (short section with a link), `CHANGELOG.md`, `UPGRADE.md` ("nothing changes for
  existing sites; Twig is opt-in per file").
- Speed check: the 200-page list from the spike, legacy vs Twig, numbers in the pull request.

---

## Stage 2 — converter (`feature/twig-convert`)

### 2.1 Printer

- `src/Template/Twig/Convert/`: reads a file with `KParser` and prints Twig from the node tree.
  - text → text, with `{{`, `{%`, `{#` in it wrapped in `{% verbatim %}`;
  - tag with content → block form; without → function form; colliding names → `cms_<name>`;
  - attributes: literal → quoted string; variable → name; "special" (node list) → concatenation of
    strings and tag functions with `~`;
  - `if` / `else_if` / `else` / `not` → Twig `if`, with the legacy operators mapped (take the
    operator set from `src/Template/ExpressionEvaluator.php`, not from memory);
  - `show x` → `{{ x }}`; `|raw` is added unless the converter can tell the value is markup-flagged at
    run time (HTML field of the template being converted) or cannot contain markup;
  - `set` → `set`, a `scope` parameter is dropped and reported; `embed` → `embed()`;
  - constructs without a Twig form are kept working through the `cms_` function and reported.
- Tests: unit tests per mapping, on source strings.

### 2.2 Names, embeds, page files

- Hyphenated names: analysis across all files of the run; rename when every setter and reader is
  converted in this run, otherwise `var()` / `set_var()`; field names always `var()`.
- Embed targets: point to `.twig` when it exists or is created in this run; a name built at run time
  is kept and reported.
- Page file: content to `<snippets>/pages/<name>.twig`, the PHP file becomes the stub, the original
  goes to `storage/template-backup/` first. PHP code other than the two Couch lines in a page file
  is reported and the file is left alone.
- Legacy snippets are never modified or removed; unreferenced ones with a `.twig` twin are listed.

### 2.3 Whitespace and `--exact`

- Default output is readable; equal after collapsing whitespace.
- `--exact`: whitespace control so that the output is byte-identical (the legacy parser removes the
  line break after every tag; Twig only after `%}` and `#}`). The report recommends it for files that
  are not HTML or contain `<pre>` / `<textarea>`.

### 2.4 Command and report

- `bin/couch template:convert <file|dir> [--write] [--exact]`. Without `--write` nothing changes.
- Report per file: renamed variables, dropped `scope` parameters, added `|raw`, kept run-time embed
  names, constructs not converted, recommendation for `--exact`.

### 2.5 Round trip

- Every legacy file of the stage-1 corpus is converted in the test run and must render like its
  original (collapsed whitespace; byte-identical for the whitespace-sensitive group with `--exact`;
  escaping differences only where `|raw` was not added, each asserted).
- A fixture site modelled on a real small Couch site (page files that only embed, field definitions
  in snippets, `func`/`call`, a variable passed between snippets with `scope='global'`, a hyphenated
  variable) is converted as a whole and compared page by page.
- Documentation: a "Converting an existing site" section in `docs/templates-twig.md` (snippets first,
  page files last; what the report means; when to delete legacy snippets).

---

## Stage 3 — formatting and editors (`feature/twig-format`)

### 3.1 `bin/couch template:format-config`

- Writes `.djlintrc` in the site root: profile for Twig, the project's indent, `custom_blocks`
  generated from the tag registry (every tag, with and without the `cms_` prefix), and the files
  converted with `--exact` excluded. Running it again updates the list and keeps other settings.
- Tests: the generated list contains core, addon and site-registered tags; a second run is stable.

### 3.2 Formatter check

- With the generated configuration, formatting the HTML files of the corpus must not change the
  output after collapsing whitespace, and formatting twice must give the same file.
- djLint is a Python tool and is not a dependency of the fork. The test runs when `djlint` is on the
  `PATH` and is skipped with a notice otherwise; the pull request states whether it ran.

### 3.3 Editor documentation

- `docs/templates-twig.md`, section "Editors": VS Code (djLint extension, format on save, file
  association), PhpStorm (built-in Twig support, djLint as file watcher or external tool), Visual
  Studio 2026 (external tool; highlighting as far as the editor offers it), and `template:lint` as a
  pre-commit or CI step.
- Each instruction is marked as tested or not tested. None of the three editors can be driven from
  the test suite; what was not tried in the editor itself is said so.

---

## Out of scope (from the design)

Removing the legacy notation; the admin panel's own templates; any way to run PHP written inside a
template; Twig from the database or from request data; schema files for field definitions.

## Open points to report back, not to decide alone

- 1.4: the stored-node mechanism does not work as proposed.
- 1.11: a Twig feature has to be removed that template authors would reasonably expect.
- 1.13: an addon cannot be made to work through the bridge without changing the addon.
- 2.1: a common legacy construct has no faithful Twig form.
