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

## What is not standard Twig

- Variables are Couch's: `{% set %}` is valid to the end of the request, and takes one variable at a
  time.
- A variable that does not exist is empty, not an error.
- `{{ … }}` does not escape what Couch knows to be HTML, and does not escape entities twice.
- Unknown tags and functions are looked up among Couch's tags.
- Templates are loaded from the snippets folder only, and only with the extension `.twig`.

Templates are code, with the rights of the site: Twig is not sandboxed, and `<cms:php>` stays removed
in both notations.
