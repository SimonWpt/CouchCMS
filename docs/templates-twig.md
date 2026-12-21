# Templates in Twig

A template can be written in [Twig](https://twig.symfony.com/) instead of `<cms:…>` tags. Both
notations work side by side: nothing changes for existing files, a site can switch file by file, and
old and new files can embed each other. Every Couch tag, including those of addons, is available in
Twig.

```twig
{# couch/snippets/pages/news.twig #}
{% template title='News', clonable=1 %}
    {{ editable(name='teaser', type='text') }}
    {{ editable(name='text', type='richtext') }}
{% endtemplate %}

{% if k_is_page %}
    <h1>{{ k_page_title }}</h1>
    {{ text }}
{% else %}
    <ul>
    {% pages masterpage='news.php', limit=10, paginate=1 %}
        <li class="{{ zebra('odd', 'even') }}">
            <a href="{{ k_page_link }}">{{ k_page_title }}</a>
            <time>{{ cms_date(k_page_date, format='d.m.Y') }}</time>
            {% if teaser %}<p>{{ teaser }}</p>{% endif %}
        </li>
        {% no_results %}<li>No news yet.</li>{% endno_results %}
        {% if k_paginated_bottom %}{{ paginator() }}{% endif %}
    {% endpages %}
    </ul>
{% endif %}
```

## Files and entry point

Twig files have the extension `.twig` and live in the snippets folder (`couch/snippets`, or the folder
set with `K_SNIPPETS_DIR`). Only files of that folder with that extension are loaded. The web server
rules that ship with the fork (`.htaccess`, `deploy/nginx-couchcms.conf.example`) refuse to serve
`.twig` files; a site with its own rules has to do the same.

A page keeps its PHP file, which becomes one line:

```php
<?php require_once( 'couch/cms.php' ); COUCH::render( 'pages/news.twig' );
```

Compiled templates are cached in `storage/cache/twig` and rebuilt when the file changes.

## Notation

| Legacy | Twig |
| --- | --- |
| `<cms:show k_page_title />` | `{{ k_page_title }}` |
| `<cms:pages masterpage='news.php'>…</cms:pages>` | `{% pages masterpage='news.php' %}…{% endpages %}` |
| `<cms:link 'news.php' />` | `{{ link('news.php') }}` |
| `<cms:if a gt '3' && b>…<cms:else />…</cms:if>` | `{% if a > 3 and b %}…{% else %}…{% endif %}` |
| `<cms:set total='5' />` | `{% set total = 5 %}` |
| `<cms:embed 'footer.html' />` | `{{ embed('footer.html') }}` |
| `"<cms:show a />-<cms:show b />"` as a parameter | `a ~ '-' ~ b` |

- A tag **with content** is a block: `{% name … %}…{% endname %}`. A tag **without content** is a
  function: `{{ name(…) }}`. A function can stand wherever Twig takes an expression, also as the
  parameter of another tag: `{{ add_querystring(link('news.php'), 'a=1') }}`.
- Parameters are written as in the legacy notation, positional or `name=value`. A value is any Twig
  expression. Separate the parameters of a block tag with commas: without them Twig may read two
  neighbours as one expression (`'b' -1` is a subtraction).
- A parameter name that is not a plain word is passed in a hash: `{{ input(type='text', name='q',
  ...{'data-id': 5}) }}`.
- Tags that a parent tag looks for have to stand directly inside it, not inside a Twig `if` or `for`:
  `no_results` in `pages`, `editable` in `repeatable`, a group or a row, `tile` in `mosaic`,
  `cms_block` in `cms_extends`, `cms_else` in `cms_if`.

## Variables

There is one set of variables, Couch's. `{{ name }}` reads it, `{% set name = … %}` writes it.

- A variable set with `{% set %}` is valid from there **to the end of the request**, also when it was
  set inside a loop or another tag, and also in files embedded later. This is the rule of PHP's
  variables, not that of `<cms:set>`, where a value set inside a tag is gone behind it.
- Variables a tag provides for its content (`k_page_title` inside `pages`, `k_count` inside `repeat`)
  are valid inside that tag, as before.
- An embedded file shares the variables of the file that embeds it, in both directions, like a PHP
  include. Named parameters of `embed()` are set as variables first.
- Twig's own local variables keep Twig's rules: the loop variable of `{% for %}`, the arguments of a
  macro, what `{% with %}` or `include … with` pass. They can be used in parameters of Couch tags
  (`{% for n in 1..3 %}{{ add(n, 1) }}{% endfor %}`), and they win over a Couch variable of the same
  name while they exist.
- Names that are not valid in Twig (with a hyphen) are read with `{{ var('my-field') }}` and written
  with `{{ set_var('my-field', value) }}`.
- `<cms:set>` with a scope is still there as `{{ cms_set(name='value', 'parent') }}`.

## Escaping

`{{ … }}` escapes its value for HTML. Not escaped is what is HTML by its nature:

- the value of a `richtext` or `nicedit` field (also inside a repeatable region),
- the output of a tag (`{{ paginator() }}`, `{{ excerptHTML(…) }}`, a block tag's result),
- `k_content`, `k_comment`, `k_search_title`, `k_search_excerpt` and the error messages of forms,
- a value marked as HTML by a function registered for that (see below).

Everything else is escaped, also fields of other types and request parameters. Text that Couch already
stored with entities (`Tom &amp; Jerry`) is not escaped twice. `{{ value|raw }}` switches escaping off
for one output; the legacy notation never escapes, so a converted template that relied on HTML in a
text field needs `|raw` there. As in every Twig template, a literal string in the template is not
escaped.

Twig filters work on the value as it is stored. For text that went through Couch's input filter this
includes entities: with `a &amp; b` stored, `{{ note|upper }}` upper-cases the entity too, and the
visitor reads `A &AMP; B`.

## Names that exist on both sides

A name that Twig has itself means Twig's: `if`, `else`, `set`, `for`, `block`, `extends`, `include`,
`date`, `not`, … Every Couch tag is also available with the prefix `cms_`, which is how the Couch tag of
such a name is written:

```twig
{{ cms_date(k_page_date, format='d.m.Y') }}
{% cms_if k_is_page %}page{{ cms_else() }}list{% endcms_if %}
{% cms_extends 'base.html' %}{% cms_block 'main' %}…{% endcms_block %}{% endcms_extends %}
```

Twig's `if`, inheritance, `include`, macros and filters work as in any Twig project and can contain
Couch tags. `while` is not part of Twig and is Couch's tag: `{% while i < 3 %}…{% endwhile %}`.
`{{ break() }}` and `{{ continue() }}` act on the nearest `each`, as in the legacy notation; in Twig
they end the pass at once.

## Custom PHP

`couch/addons/kfunctions.php` can add functions for Twig files:

```php
$FUNCS->register_function( 'initials', function( $name ){
    return strtoupper( substr( (string)$name, 0, 1 ) );
} );

// the third parameter marks the result as HTML: it is not escaped
$FUNCS->register_function( 'badge', function( $text ){
    return '<span class="badge">' . htmlspecialchars( (string)$text, ENT_QUOTES, 'UTF-8' ) . '</span>';
}, 1 );
```

A function gets its parameters as PHP values and returns one (also an array). A name that is a tag, a
function of Twig or already registered is refused. Tags registered with `register_tag()` are available
in Twig without further ado.

## Mixing with legacy files

- From a legacy file: `<cms:twig 'part.twig' />`.
- From a Twig file: `{{ embed('part.html') }}` runs a legacy snippet, `{{ embed('part.twig') }}` or
  Twig's `include` a Twig file.
- `cms_extends` works with a legacy base file. Twig's own `extends` takes Twig files only.

## Tags whose content is kept

`config_list_view`, `config_form_view` and a function for a conditional field
(`{% func _into='my_cond', … %}`) do not run their content where it stands: Couch stores it and runs it
later, in the admin panel. In a Twig file what is stored is a reference to that part of the file.

- After changing such a part, open the template in the browser as super-admin, as after any change of
  a template's definition. Until then the admin panel shows a note instead of running the old part
  against the new file.
- Inside such a part only Couch's variables exist. A Twig loop variable or macro argument from outside
  is not available there.
- For a conditional field the admin panel also builds JavaScript from the function. It can do that for
  `cms_if` / `else_if` / `cms_else` with comparisons of a field against a value or another field,
  joined by `and` / `or`. For anything else give the JavaScript yourself with `{% alt_js %}`, as in the
  legacy notation. Twig's own `if` is evaluated when the page is saved but not mirrored in the browser.

## White space

Twig's rules apply in a Twig file. They differ from the legacy parser in one point: the legacy parser
drops the line break behind **every** tag, Twig only the one behind `{% … %}`. A `{{ … }}` at the end of
a line keeps its line break; write `{{ … -}}` to remove it together with the white space that follows.
This matters where white space is content: plain-text mails, CSV, `<pre>`.

## Errors

A mistake in a Twig file is reported to the super-admin with file and line, and with a hint where the
message of Twig alone would not help (an unknown tag, a block without its end, a parameter name that
needs the hash form). Other visitors get the generic error page; the message goes to the log.

```sh
bin/couch template:lint                 # all .twig files of the snippets folder
bin/couch template:lint pages/news.twig mails/
```

checks files without rendering them: exit code 0 when nothing was found, 1 with findings.

## Converting an existing site

`bin/couch template:convert` writes legacy templates in Twig. It reads a file with the legacy parser -
what it sees is what Couch would run - and prints Twig from that.

```sh
bin/couch template:convert snippets/footer.html     # shows the Twig source and the report
bin/couch template:convert couch/snippets --write   # every snippet
bin/couch template:convert news.php --write         # a page file
bin/couch template:convert . --write                # the whole site
```

Without `--write` nothing is changed. With it:

- A **snippet** gets a `.twig` file next to it (`footer.html` → `footer.twig`) and stays as it is, so
  that files that are not converted yet keep working. A Twig file that exists is not overwritten
  (`--force` does).
- A **page file** hands its template to `<snippets>/pages/<name>.twig` and becomes the one line that
  renders it. The original is copied to `storage/template-backup/<date>-<time>/` first. PHP code of
  the site's own in front of the template, in the block that loads Couch (a `header()` call, say),
  stays in the page file and runs before the Twig file is rendered. A page file with PHP code inside
  or behind its template is left alone and named.
- An `embed` in a converted file names the Twig version of a snippet where there is one, or one is
  written in the same run; otherwise it keeps naming the legacy file, which works as well.

**Order of work:** the snippets first, the page files last. A site can stay half converted as long as
you like. After a page file was converted, open it in the browser as super-admin once, as after any
change of a template's definition.

### What the converter writes

| Legacy | Twig |
| --- | --- |
| `<cms:show k_page_id />` | `{{ k_page_id }}` |
| `<cms:show my_text />` | `{{ my_text\|raw }}` (see below) |
| `<cms:if a gt '3' && "<cms:not b />">…<cms:else_if c />…</cms:if>` | `{% if a > '3' and not b %}…{% elseif c %}…{% endif %}` |
| `<cms:set a='1' 'global' />` | `{% set a = '1' %}` |
| `<cms:embed 'inc/head.html' title='x' />` | `{{ embed('inc/head.twig', title='x') }}` |
| `<cms:pages folder="<cms:show f />-<cms:get 'x' />">` | `{% pages folder=f ~ '-' ~ get('x') %}` |
| `class="<cms:if k_count=='1'>first</cms:if>"` in a parameter | `(k_count == '1' ? 'first' : '')` |
| a loop inside a parameter | captured in front of the tag: `{% set tmp_… %}…{% endset %}` |
| `<cms:show my-var />` | `{{ my_var }}`, or `{{ var('my-var') }}` (see below) |

Text in which Twig would read `{{`, `{%` or `{#` as its own is wrapped in `{% verbatim %}`. Inside the
function of a conditional field, conditions stay Couch's tag (`cms_if`), because the admin panel builds
its JavaScript from them. A function whose conditions hold a tag (`<cms:not …>`, `<cms:arr_val_exists …>`)
stays legacy code as a whole, for the same reason. In a file that begins with `<cms:extends>` the blocks
that follow it move into `{% cms_extends %}`.

The legacy notation drops the white space at the ends of a parameter that is not a constant. Where that
can matter - a value put together from tags, a text field, a captured part - the converter writes `|trim`.

### What the report says

Every line of the report names the file, the line and one of these:

- **raw** - `|raw` was added. The legacy notation never escapes, Twig does, so the converter keeps the
  meaning of every value that might hold HTML. It adds nothing where that cannot matter: richtext
  fields and what else Couch marks as HTML are put out as they are anyway, and ids, counts, dates,
  names and links cannot hold a character that escaping would change. Remove `|raw` wherever the value
  is plain text: that is the point of escaping. With `--no-raw` the converter adds none and the report
  names the values that are escaped now; inside a longer expression they get `|e`.
- **scope** - a variable is set inside a tag like `pages`, `repeat` or `capture` without `'global'`,
  and the template can tell the difference: it reads the variable behind that tag, or the variable has
  a value from outside as well, or a loop inside another loop reads it before it is set. In the legacy
  notation such a value was gone behind the tag; in Twig it stays. Usually that is what the author wanted all along. `{{ cms_set(name='value') }}` is the old
  behaviour.
- **renamed** - a variable with a hyphen got an underscore (`list-title` → `list_title`). This is done
  only if every place that names the variable is in a file converted in the same run, and is a place
  the converter rewrites. Otherwise the name stays and is written `var('list-title')` /
  `set_var('list-title', …)`. The same goes for variables the templates do not set themselves
  (`frm_your-name`, a variable of an addon), and for names used in the code of addons. A later run
  keeps the names of an earlier one.
- **embed** - an embedded file that stays a legacy file: it has no Twig version, it shares the name of
  that version with another file (`part.html` and `part.inc`), its name is put together at run time, or `<cms:embed>` is used with content.
- **kept** - something that has no Twig form where it stands and is kept as legacy code,
  `{{ cms_embed(code='…') }}`: a tag the site does not know (a Twig file with an unknown tag does not
  run at all, a legacy file fails only when it gets there), or a loop inside the condition of `while`.

At the end the report lists the legacy snippets that have a Twig version and are named by no file in
use any more. Deleting them is up to you. If a file embeds by a name that is put together at run time
(`<cms:embed "<cms:show k_template_name />.html" />`), the report says so: such a name is written
nowhere, and it keeps pointing to the legacy file.

### White space

By default the page is the same once runs of white space count as one blank, which is all HTML cares
about. Where the legacy parser dropped the line break behind a tag and nothing else stands between the
output and what follows, the converter writes `{{ … -}}`, which removes exactly that line break.

`--exact` keeps the output the same byte for byte. Use it where white space is content: mail bodies,
CSV, JSON, `<pre>`, `<textarea>`. (The content of `send_mail` without `html='1'`, `nl2br`, `capture` and
the like is always kept exact, and wrapped in `{# djlint:off #}` … `{# djlint:on #}` where it has more
than one line.) The converter then writes `{{ … }}{##}` where a line break has to go
and the indentation behind it has to stay, and `{# djlint:off #}` in the first line, which keeps the
formatter away from the file (see [Formatting](#formatting)). The report recommends `--exact` for files that hold no HTML
or hold `<pre>` / `<textarea>`. Line breaks are written the Unix way; Twig reads every kind as that.

### What changes

- Variables: a value set inside a tag stays set behind it (the **scope** lines of the report).
- Escaping: only where `|raw` is removed afterwards, or with `--no-raw`.
- Arrays in conditions: the legacy notation counted every array as empty text, in Twig an array with
  entries is true. The report names variables that the templates fill with an array and test this way.
- Nothing else is meant to. The converter is tested by converting every legacy template of the
  equivalence corpus and a small site, and comparing the pages. Do the same after a run: look at the
  pages, and keep the report.

## Formatting

Twig files are formatted with [djLint](https://djlint.com), a Python tool that is not part of the fork
(`pipx install djlint` or `uv tool install djlint`; tested with version 1.54). It needs to know Couch's
block tags:

```sh
bin/couch template:format-config        # writes .djlintrc in the folder of the site
djlint --reformat couch/snippets        # formats
djlint --check couch/snippets           # only says what it would change; exit code 1 if there is something
```

`.djlintrc` names every block tag of the site, those of the enabled addons and of `kfunctions.php`
included, and the files to leave alone. Run the command again after such a tag or file was added: it
brings both lists up to date and keeps every other setting. `--indent=2` sets the width of a level;
without it djLint takes `.editorconfig`, or 4. Commit the file, so that everybody formats alike.

The settings the command starts with keep djLint from rewriting anything but white space. Leave them on:
with its own defaults it changes `'…'` to `"…"`, and Twig reads `#{…}` in double quotes as code.

**What to look at**

- White space that is content: djLint indents the text inside `send_mail`, `nl2br`, `escape_json` and the
  like as well. Put `{# djlint:off #}` in front of such a part and `{# djlint:on #}` behind it, or
  `{# djlint:off #}` alone into the first line of a file (a text mail, CSV) and run
  `template:format-config` again. The converter writes these comments itself. Twig drops them. `<pre>`
  and `<textarea>` are left alone anyway.
- Twig drops the line break behind `{% … %}`. Two lines that each hold such a tag therefore have nothing
  between their output, but a blank once the second line is indented. This shows only between words or
  inline elements; `{%- … %}` removes it.
- Inside `{% if %}` djLint makes all quotes single. A text there that uses `"#{…}"` has to be put
  together with `~` instead.
- djLint skips folders called `build`, `dist`, `venv` and the like, also inside the snippets folder.

## Editors

Every editor runs the same djLint with the same `.djlintrc`, so the result does not depend on the editor.

**Visual Studio Code** - *tested* (VS Code 1.151, extension djLint 2026.12.5: formatting on save gives the
same file as the command line, and files marked with `djlint:off` stay as they are).
Install the extensions `monosans.djlint` (brings its own djLint) and `mblode.twig-language-2` (VS Code does
not know Twig by itself), and put this into `.vscode/settings.json`:

```json
{
    "[twig]": {
        "editor.defaultFormatter": "monosans.djlint",
        "editor.formatOnSave": true
    },
    "djlint.useEditorIndentation": false
}
```

Without the last line the extension indents by `editor.tabSize` and not by what `.djlintrc` says.

**PhpStorm** - *not tested*. Twig highlighting comes with PhpStorm (plugin "Twig"). Install djLint and add
a watcher under Settings | Tools | File Watchers (or the same as a tool under Tools | External Tools, to
run it by hand):

| Field | Value |
| --- | --- |
| File type | Twig |
| Program | the path of `djlint` |
| Arguments | `--reformat --quiet --warn "$FilePath$"` |
| Output paths to refresh | `$FilePath$` |
| Working directory | `$ProjectFileDir$` |

Do not use PhpStorm's own "Reformat Code" for these files as well: it has rules of its own.

**Visual Studio 2026** - *not tested*. Install djLint and add it under Tools | External Tools: command the
path of `djlint.exe`, arguments `--reformat --quiet --warn "$(ItemPath)"`, initial directory
`$(SolutionDir)`; save the file before running it. We do not know of Twig highlighting in Visual Studio
itself; the extension PHP Tools by Devsense describes it. Without one, open `.twig` files with the HTML
editor (Tools | Options | Text Editor | File Extension).

**Before a commit, or in CI** - *the commands are tested*:

```sh
bin/couch template:lint && djlint --check --quiet couch/snippets
```

`template:lint` starts the site and therefore needs an installed one.

## What is not standard Twig

- Variables are Couch's: `{% set %}` is valid to the end of the request, and takes one variable at a
  time.
- A variable that does not exist is empty, not an error.
- `{{ … }}` does not escape what Couch knows to be HTML, and does not escape entities twice.
- Unknown tags and functions are looked up among Couch's tags.
- Templates are loaded from the snippets folder only, and only with the extension `.twig`.

Templates are code, with the rights of the site: Twig is not sandboxed, and `<cms:php>` stays removed
in both notations.
