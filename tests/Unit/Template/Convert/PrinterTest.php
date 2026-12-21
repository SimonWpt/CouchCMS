<?php

declare(strict_types=1);

namespace CouchCMS\Tests\Unit\Template\Convert;

use CouchCMS\Template\Twig\Convert\Dialect;
use CouchCMS\Template\Twig\Convert\LegacyReader;
use CouchCMS\Template\Twig\Convert\Note;
use CouchCMS\Template\Twig\Convert\Printer;
use CouchCMS\Template\Twig\Convert\Site;
use CouchCMS\Template\Twig\EnvironmentFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Twig\Source;

/** The legacy notation, construct by construct, and what the converter writes for it. */
final class PrinterTest extends TestCase
{
    private const array NO_TAGS = ['nosuchtag', 'my-tag'];

    public static function setUpBeforeClass(): void
    {
        if (!defined('K_COUCH_DIR')) {
            define('K_COUCH_DIR', dirname(__DIR__, 4) . '/couch/');
        }
        require_once K_COUCH_DIR . 'parser/parser.php';
    }

    protected function setUp(): void
    {
        $GLOBALS['FUNCS'] = new class {
            /** @param array<int, mixed> $args */
            public function dispatch_event(string $event, array $args = []): bool
            {
                return false;
            }
        };
    }

    /** @return iterable<string, array{string, string}> */
    public static function mappings(): iterable
    {
        // output
        yield 'a variable that may hold HTML keeps its meaning with |raw' => ['<cms:show my_text />', '{{ my_text|raw }}'];
        yield 'ids, counts and names cannot hold HTML' => ['<cms:show k_page_id />/<cms:show k_count />/<cms:show k_page_name />/<cms:show k_is_page />/<cms:show k_template_is_clonable />/<cms:show k_site_link />/<cms:show k_page_link />/<cms:show k_page_title />', '{{ k_page_id }}/{{ k_count }}/{{ k_page_name }}/{{ k_is_page }}/{{ k_template_is_clonable }}/{{ k_site_link }}/{{ k_page_link }}/{{ k_page_title|raw }}'];
        yield 'a richtext field is HTML by itself' => ['<cms:show body />|<cms:show k_content />', '{{ body }}|{{ k_content }}'];
        yield 'a constant' => ["<cms:show 'a \\'b\\' \\\\ c' />", "{{ 'a \\'b\\' \\\\\\\\ c' }}"];
        yield 'a quoted tag is the tag' => ['<cms:show "<cms:link \'news.php\' />" />', "{{ link('news.php') }}"];
        yield 'quoted text with tags is its parts' => ['<cms:show "a-<cms:show k_page_id />-<cms:gravatar \'x\' />" />', "a-{{ k_page_id }}-{{ gravatar('x') }}"];
        yield 'show with more parameters stays a tag' => ["<cms:show my_arr as_json='1' />", '{{ show(my_arr, as_json=1) }}'];
        yield 'a path into an array' => ['<cms:show zoo.mammals.0 />', '{{ zoo.mammals.0|raw }}'];
        yield 'a name Twig cannot write' => ['<cms:show my-field />|<cms:show a..b />', "{{ var('my-field')|raw }}|{{ var('a..b')|raw }}"];
        yield 'a word of Twig as a name' => ['<cms:show in />', "{{ var('in')|raw }}"];

        // tags
        yield 'a tag without content is a function' => ["<cms:link 'news.php' />", "{{ link('news.php') }}"];
        yield 'a tag with content is a block' => ["<cms:pages masterpage='news.php' limit='10' paginate=\"1\">x</cms:pages>", "{% pages masterpage='news.php', limit=10, paginate=1 %}x{% endpages %}"];
        yield 'a variable as a parameter' => ['<cms:pages folder=my_folder id=k_page_id>x</cms:pages>', '{% pages folder=my_folder, id=k_page_id %}x{% endpages %}'];
        yield 'names of Twig get the prefix' => ["<cms:date k_page_date format='Y' /><cms:block 'a'>x</cms:block><cms:dump /><cms:is 'a' in=arr />", "{{ cms_date(k_page_date, format='Y') }}{% cms_block 'a' %}x{% endcms_block %}{{ dump() }}{{ cms_is('a', ...{'in': arr}) }}"];
        yield 'a parameter name that is no plain word' => ["<cms:input type='text' name='q' data-id='5' aria-label=\"x\" />", "{{ input(type='text', name='q', ...{'data-id': 5, 'aria-label': 'x'}) }}"];
        yield 'a parameter behind one whose name is no plain word' => ["<cms:input data-id='5' name='q' />", "{% input ...{'data-id': 5}, name='q' %}{% endinput %}"];
        yield 'a number that is not written the plain way stays text' => ["<cms:foo '007' '1.5' '-1' '0' '12' />", "{{ foo('007', '1.5', '-1', 0, 12) }}"];
        yield 'a nameless parameter behind a named one' => ["<cms:foo a='1' 'b' />", "{% foo a=1, 'b' %}{% endfoo %}"];
        yield 'tags in a parameter' => ['<cms:pages folder="<cms:show k_folder_name />" custom_field="a=<cms:show x />|b=<cms:get \'y\' />">x</cms:pages>', "{% pages folder=k_folder_name, custom_field='a=' ~ x ~ '|b=' ~ get('y') %}x{% endpages %}"];
        yield 'a tag in a tag in a parameter' => ['<cms:a b="<cms:c d="<cms:e />-" />" />', "{{ a(b=c(d=e() ~ '-')) }}"];
        yield 'a condition in a parameter' => ['<cms:a class="x <cms:if k_count == \'1\'>first<cms:else_if k_count gt \'5\' />late<cms:else />other</cms:if>" />', "{{ a(class='x ' ~ (k_count == '1' ? 'first' : (k_count > '5' ? 'late' : 'other'))) }}"];
        yield 'a condition without else in a parameter' => ['<cms:a b="<cms:if c>d</cms:if>" />', "{{ a(b=(c ? 'd' : '')) }}"];
        yield 'a loop in a parameter is captured first' => ['<cms:pages id="<cms:each ids><cms:show item />,</cms:each>">x</cms:pages>', "{% set tmp_1 %}{% each ids %}{{ item|raw }},{% endeach %}{% endset %}{% pages id=tmp_1 %}x{% endpages %}"];
        yield 'ignore' => ['<cms:ignore>a<cms:show b /></cms:ignore>', '{% ignore %}a{{ b|raw }}{% endignore %}'];

        // conditions
        yield 'if' => ['<cms:if k_is_page>a</cms:if>', '{% if k_is_page %}a{% endif %}'];
        yield 'if, else_if, else' => ["<cms:if a == '1'>x<cms:else_if b ne c />y<cms:else />z</cms:if>", "{% if a == '1' %}x{% elseif b != c %}y{% else %}z{% endif %}"];
        yield 'operators' => ["<cms:if a lt '1' && b gt '2' || (c le d && e ge 'f') || g eq 'h' || i='j'>x</cms:if>", "{% if a < '1' and b > '2' or (c <= d and e >= 'f') or g == 'h' or i == 'j' %}x{% endif %}"];
        yield 'not' => ['<cms:if "<cms:not k_is_page />" && "<cms:not a == \'1\' />">x</cms:if>', "{% if not k_is_page and not (a == '1') %}x{% endif %}"];
        yield 'a tag as a condition' => ['<cms:if "<cms:not_empty text />">x</cms:if>', '{% if not_empty(text) %}x{% endif %}'];
        yield 'a tag compared' => ['<cms:if k_count == "<cms:get \'n\' />">x</cms:if>', "{% if k_count == get('n') %}x{% endif %}"];
        yield 'a loop as a condition is captured first' => ['<cms:if "<cms:pages limit=\'1\'>1</cms:pages>">x<cms:else />y</cms:if>', '{% set tmp_1 %}{% pages limit=1 %}1{% endpages %}{% endset %}{% if tmp_1 %}x{% else %}y{% endif %}'];
        yield 'a loop in else_if is captured when it is its turn' => ['<cms:if a>x<cms:else_if "<cms:pages>1</cms:pages>" />y<cms:else />z</cms:if>', '{% if a %}x{% else %}{% set tmp_1 %}{% pages %}1{% endpages %}{% endset %}{% if tmp_1 %}y{% else %}z{% endif %}{% endif %}'];
        yield 'an else that is not the last stays the tag' => ['<cms:if a>x<cms:else />y<cms:else_if b />z</cms:if>', '{% cms_if a %}x{{ cms_else() }}y{{ else_if(b) }}z{% endcms_if %}'];
        yield 'while and not as tags' => ["<cms:while i lt '3'>x</cms:while><cms:not a />", "{% while i < '3' %}x{% endwhile %}{{ cms_not(a) }}"];
        yield 'the function of a conditional field keeps the tag' => ["<cms:func _into='my_cond' color=''><cms:if color=='red'>show<cms:else />hide</cms:if></cms:func>", "{% func _into='my_cond', color='' %}{% cms_if color == 'red' %}show{{ cms_else() }}hide{% endcms_if %}{% endfunc %}"];

        // variables
        yield 'set' => ["<cms:set a='1' /><cms:set b=a /><cms:set c=\"x<cms:show a />\" />", "{% set a = '1' %}{% set b = a %}{% set c = 'x' ~ a %}"];
        yield 'set with a scope' => ["<cms:set a='1' 'global' /><cms:set b='2' scope='parent' />", "{% set a = '1' %}{% set b = '2' %}"];
        yield 'set from a loop' => ['<cms:set list="<cms:pages><cms:show k_page_id />,</cms:pages>" />', '{% set list %}{% pages %}{{ k_page_id }},{% endpages %}{% endset %}{% set list = list|trim %}'];
        yield 'set of a name Twig cannot write' => ["<cms:set my-var='1' /><cms:set a.b=c />", "{% do set_var('my-var', '1') %}{% do set_var('a.b', c) %}"];
        yield 'set that only the tag can do' => ["<cms:set a='[1]' is_json='1' />", "{{ cms_set(a='[1]', is_json=1) }}"];
        yield 'incr takes a name' => ["<cms:incr n /><cms:incr my-n '2' />", "{{ incr(n) }}{{ cms_embed(code='<cms:incr my-n \\'2\\' />') }}"];

        // embed
        yield 'embed of a converted snippet' => ["<cms:embed 'inc/head.html' title='x' count=n />", "{{ embed('inc/head.twig', title='x', count=n) }}"];
        yield 'embed with a name for the file' => ["<cms:embed value='inc/head.html'/>", "{{ embed('inc/head.twig') }}"];
        yield 'embed of a legacy snippet' => ["<cms:embed 'old.html' />", "{{ embed('old.html') }}"];
        yield 'embed by a computed name' => ['<cms:embed "<cms:show k_template_name />.html" /><cms:embed which />', "{{ embed(k_template_name ~ '.html') }}{{ embed(which) }}"];
        yield 'embed of code' => ['<cms:embed code=my_code />', '{{ cms_embed(code=my_code) }}'];
        yield 'embed with content' => ["<cms:embed 'inc/head.html'>x</cms:embed>", "{% cms_embed 'inc/head.html' %}x{% endcms_embed %}"];

        // what has no Twig form
        yield 'an unknown tag is kept' => ["a<cms:nosuchtag x='1'>b<cms:show c /></cms:nosuchtag>d", "a{{ cms_embed(code='<cms:nosuchtag x=\\'1\\'>b<cms:show c /></cms:nosuchtag>') }}d"];
        yield 'a loop in the condition of while is kept' => ['<cms:while "<cms:pages>1</cms:pages>">x</cms:while>', "{{ cms_embed(code='<cms:while \"<cms:pages>1</cms:pages>\">x</cms:while>') }}"];

        // text
        yield 'text that looks like Twig' => ['<p>{{ item.name }} and {% x %}</p> {# no #} tail', '<p>{% verbatim %}{{ item.name }} and {% x %}</p> {# no #}{% endverbatim %} tail'];
        yield 'text that names endverbatim' => ['a {{ b }} {% endverbatim %}', "a {{ '{{' }} b }} {{ '{%' }} endverbatim %}"];
    }

    #[DataProvider('mappings')]
    public function testMapping(string $legacy, string $twig): void
    {
        [$code] = self::convert($legacy);

        self::assertSame($twig, $code);
    }

    /** @return iterable<string, array{string, string, string}> legacy, default, exact */
    public static function lineBreaks(): iterable
    {
        yield 'behind a block Twig drops the line break as well' => [
            "<cms:pages>\n  <li><cms:show k_page_id /></li>\n</cms:pages>\nend",
            "{% pages %}\n  <li>{{ k_page_id }}</li>\n{% endpages %}\nend",
            "{% pages %}\n  <li>{{ k_page_id }}</li>\n{% endpages %}\nend",
        ];
        yield 'behind an output only the line break is removed when nothing else is in between' => [
            "<cms:show k_page_id />\n<cms:show k_count />\nend\n",
            "{{ k_page_id -}}\n{{ k_count -}}\nend\n",
            "{{ k_page_id -}}\n{{ k_count -}}\nend\n",
        ];
        yield 'behind an output in front of white space' => [
            "<p>\n  <cms:show k_page_id />\n  <b>x</b>\n</p>",
            "<p>\n  {{ k_page_id }}\n  <b>x</b>\n</p>",
            "<p>\n  {{ k_page_id }}{##}\n  <b>x</b>\n</p>",
        ];
        yield 'an empty line stays' => [
            "<cms:if a>\n\nx\n</cms:if>\n\n<cms:show k_count />\n\ny",
            "{% if a %}\n\nx\n{% endif %}\n\n{{ k_count }}\n\ny",
            "{% if a %}\n\nx\n{% endif %}\n\n{{ k_count }}{##}\n\ny",
        ];
        yield 'else' => [
            "<cms:if a>\n  x\n<cms:else />\n  y\n</cms:if>\n",
            "{% if a %}\n  x\n{% else %}\n  y\n{% endif %}\n",
            "{% if a %}\n  x\n{% else %}\n  y\n{% endif %}\n",
        ];
        yield 'windows line breaks' => [
            "<cms:if a>\r\nx\r\n</cms:if>\r\n",
            "{% if a %}\nx\n{% endif %}\n",
            "{% if a %}\nx\n{% endif %}\n",
        ];
        yield 'inside nl2br every line break counts: it would become <br />' => [
            "<p>\n  <cms:nl2br>\n    <cms:show k_page_id />\n  </cms:nl2br>\n</p>",
            "<p>\n  {# djlint:off #}{% nl2br %}\n    {{ k_page_id }}{##}\n  {% endnl2br %}\n{# djlint:on #}\n</p>",
            "<p>\n  {% nl2br %}\n    {{ k_page_id }}{##}\n  {% endnl2br %}\n</p>",
        ];
        yield 'inside escape_json every line break counts: it would end up in the string' => [
            "\"<cms:escape_json>\n  <cms:show k_page_id />\n  </cms:escape_json>\"",
            "\"{# djlint:off #}{% escape_json %}\n  {{ k_page_id }}{##}\n  {% endescape_json %}\n{# djlint:on #}\"",
            "\"{% escape_json %}\n  {{ k_page_id }}{##}\n  {% endescape_json %}\"",
        ];
        yield 'a line break inside a parameter belongs to the value, but not at its ends' => [
            "<cms:set a=\"\n<cms:pages>\n<cms:show k_page_id />\n  x</cms:pages>\" />",
            "{% set a %}{% pages %}\n{{ k_page_id }}{##}\n  x{% endpages %}{% endset %}{% set a = a|trim %}",
            "{% set a %}{% pages %}\n{{ k_page_id }}{##}\n  x{% endpages %}{% endset %}{% set a = a|trim %}",
        ];
    }

    #[DataProvider('lineBreaks')]
    public function testLineBreaks(string $legacy, string $default, string $exact): void
    {
        self::assertSame($default, self::convert($legacy)[0]);
        self::assertSame($exact, self::convert($legacy, exact: true)[0]);
    }

    /** @return iterable<string, array{string, string}> */
    public static function guarded(): iterable
    {
        yield 'one line needs no guard' => ['<cms:nl2br>a b</cms:nl2br>', '{% nl2br %}a b{% endnl2br %}'];
        yield 'a text mail' => [
            "<cms:send_mail to='a'>\nHello\n<cms:alt_body>\nx\n</cms:alt_body></cms:send_mail>\n",
            "{# djlint:off #}{% send_mail to='a' %}\nHello\n{% alt_body %}\nx\n{% endalt_body %}{% endsend_mail %}\n{# djlint:on #}\n",
        ];
        yield 'an HTML mail is markup, its text version is not' => [
            "<cms:send_mail to='a' html='1'><b>\nHello</b><cms:alt_body>\nx</cms:alt_body></cms:send_mail>",
            "{% send_mail to='a', html=1 %}<b>\nHello</b>{# djlint:off #}{% alt_body %}\nx{% endalt_body %}\n{# djlint:on #}{% endsend_mail %}",
        ];
        yield 'captured text' => ["<cms:capture into='x'>\na\nb</cms:capture>", "{# djlint:off #}{% capture into='x' %}\na\nb{% endcapture %}\n{# djlint:on #}"];
        yield 'captured markup' => ["<cms:capture into='x'>\n<b>a</b>\n</cms:capture>", "{% capture into='x' %}\n<b>a</b>\n{% endcapture %}"];
    }

    #[DataProvider('guarded')]
    public function testTextWhoseWhiteSpaceCountsIsKeptFromTheFormatter(string $legacy, string $twig): void
    {
        self::assertSame($twig, self::convert($legacy)[0]);
        self::assertStringNotContainsString('djlint', self::convert($legacy, exact: true)[0], 'With --exact the whole file is marked');
    }

    public function testNotesSayWhatTheAuthorShouldLookAt(): void
    {
        [, $notes] = self::convert(<<<'TPL'
            <cms:set found='0' />
            <cms:pages>
                <cms:set found='1' />
                <cms:set inner='x' 'global' />
                <cms:show title />
            </cms:pages>
            <cms:if found><cms:show inner /></cms:if>
            <cms:embed 'old.html' />
            <cms:nosuchtag />
            <cms:show my-field /><cms:show my-field />
            <cms:set a='1' />
            <cms:repeat '2'><cms:set a='2' /><cms:set a='3' /><cms:set b='4' /><cms:set b='5' /></cms:repeat>
            TPL);

        $lines = array_map(static fn(Note $note): string => $note->kind . ':' . $note->line . ':' . $note->message, $notes);
        self::assertCount(1, preg_grep('~^scope:3:"found" is set inside <cms:pages> and read behind it~', $lines) ?: [], implode("\n", $lines));
        self::assertCount(0, preg_grep('~^scope:.*"inner"~', $lines) ?: []);
        self::assertCount(1, preg_grep('~^scope:12:"a" is set inside <cms:repeat> and has a value from outside~', $lines) ?: [], implode("\n", $lines));
        self::assertCount(0, preg_grep('~^scope:.*"b"~', $lines) ?: []);
        self::assertCount(1, preg_grep('~^raw:5:"title" got \|raw~', $lines) ?: []);
        self::assertCount(1, preg_grep('~^embed:8:"old.html" has no Twig version~', $lines) ?: []);
        self::assertCount(1, preg_grep('~^kept:9:<cms:nosuchtag> is not a tag of this site~', $lines) ?: []);
        self::assertCount(1, preg_grep('~^renamed:\d+:"my-field" is called "my_field" now~', $lines) ?: []);
        self::assertCount(1, preg_grep("~^info:0:The scope 'global' was removed from 1 <cms:set>~", $lines) ?: []);
    }

    public function testWithoutRawNothingIsAddedAndThePlacesAreNamed(): void
    {
        [$code, $notes] = self::convert('<cms:show title />|<cms:show body />|<cms:show k_page_id />', raw: false);

        self::assertSame('{{ title }}|{{ body }}|{{ k_page_id }}', $code);
        self::assertCount(1, $notes);
        self::assertStringContainsString('"title" is escaped now', $notes[0]->message);
    }

    public function testWithoutRawTheVariablesInsideAnExpressionAreEscapedToo(): void
    {
        $legacy = '<cms:show "<cms:if k_page_id><b><cms:show user_text /></b></cms:if>" />';
        [$code, $notes] = self::convert($legacy, raw: false);
        self::assertSame("{{ (k_page_id ? '<b>' ~ user_text|e ~ '</b>' : '')|raw }}", $code);
        self::assertCount(1, $notes);
        self::assertStringContainsString('"user_text" is escaped now inside an expression', $notes[0]->message);

        [$code, $notes] = self::convert($legacy);
        self::assertSame("{{ (k_page_id ? '<b>' ~ user_text ~ '</b>' : '')|raw }}", $code);
        self::assertSame([Note::RAW], array_map(static fn(Note $note): string => $note->kind, $notes));

        // a parameter is a value, not an output
        [$code] = self::convert('<cms:show "<cms:if k_page_id><cms:foo a="<cms:show user_text />" /></cms:if>" />', raw: false);
        self::assertSame("{{ (k_page_id ? foo(a=user_text) : '')|raw }}", $code);
    }

    public function testAValueThatSurvivesIntoTheNextRunOfAnInnerLoopIsNamed(): void
    {
        $scope = static fn(string $legacy): array => array_values(array_map(
            static fn(Note $note): string => $note->line . ':' . $note->message,
            array_filter(self::convert($legacy)[1], static fn(Note $note): bool => $note->kind === Note::SCOPE),
        ));

        $notes = $scope("<cms:repeat '2'>\n<cms:repeat '2'><cms:if k_count=='1'>\n<cms:set f='1' /></cms:if><cms:if f>F</cms:if></cms:repeat></cms:repeat>");
        self::assertCount(1, $notes);
        self::assertStringStartsWith('3:"f" is set inside <cms:repeat>, which runs again and again inside <cms:repeat>.', $notes[0]);
        self::assertCount(1, $scope("<cms:pages><cms:repeat '2'><cms:show f /><cms:set f='1' /></cms:repeat></cms:pages>"));

        // set first and read afterwards, or not inside a loop: no difference
        self::assertSame([], $scope("<cms:repeat '2'><cms:repeat '2'><cms:set f='1' /><cms:if f>F</cms:if></cms:repeat></cms:repeat>"));
        self::assertSame([], $scope("<cms:repeat '2'><cms:if k_count=='1'><cms:set f='1' /></cms:if><cms:if f>F</cms:if></cms:repeat>"));
        self::assertSame([], $scope("<cms:hide><cms:repeat '2'><cms:show f /><cms:set f='1' /></cms:repeat></cms:hide>"));
    }

    /**
     * @return array{string, list<Note>}
     */
    private static function convert(string $legacy, bool $exact = false, bool $raw = true): array
    {
        $isTag = static fn(string $name): bool => !in_array($name, self::NO_TAGS, true);
        $site = new Site(['inc/head.html' => 'inc/head.twig'], str_contains($legacy, 'nosuchtag />') ? ['my-field' => 'my_field'] : [], ['body']);
        $printer = new Printer(new Dialect($isTag), $site, 'tmp_', $exact, $raw);
        $code = $printer->print(LegacyReader::read($legacy));

        // whatever the converter writes has to be a Twig file
        $twig = EnvironmentFactory::create(sys_get_temp_dir(), sys_get_temp_dir() . '/couch-convert-test-cache', 'UTF-8', $isTag, ['config_list_view', 'config_form_view'], []);
        $twig->parse($twig->tokenize(new Source($code, 'converted.twig')));

        return [$code, $printer->notes()];
    }
}
