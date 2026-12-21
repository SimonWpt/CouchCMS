<?php

declare(strict_types=1);

namespace CouchCMS\Tests\Twig;

use CouchCMS\Tests\Support\TwigTestCase;

/**
 * `{{ … }}` escapes, except for values that are HTML by their nature: richtext fields, the output of a
 * tag, and what the template builds itself. Tested in both directions - text that must not become markup
 * and markup that must not be shown as text - because either failure is invisible from the other side.
 *
 * Variables that hold HTML and are marked where they are set (inventory):
 *   fields of type richtext and nicedit (KWebpage::set_context, cms:show_repeatable)
 *   k_error, k_persist_error and the items cms:each makes of them (cms:form, data-bound forms)
 *   k_search_title, k_search_excerpt (cms:search), k_content (tag-pairs with a content variable)
 *   k_comment (cms:comments; tested in tests/Security/TwigTemplateInjectionTest.php)
 */
final class EscapingTest extends TwigTestCase
{
    private const string PAGE = "masterpage='news.php' page_name='erste'";

    public function testTextComesOutAsTextAndRichtextAsMarkup(): void
    {
        $this->pair(
            'esc/fields',
            "<cms:pages " . self::PAGE . ">T=[<cms:show k_page_title />] TE=[<cms:show teaser />] TX=[<cms:show text />] H=[<cms:show html />]<cms:show_repeatable 'images' limit='1'> R=[<cms:show title />|<cms:show body />]</cms:show_repeatable></cms:pages>",
            "{% pages " . self::PAGE . " %}T=[{{ k_page_title }}] TE=[{{ teaser }}] TX=[{{ text }}] H=[{{ html }}] HR=[{{ html|raw }}]{% show_repeatable 'images' limit=1 %} R=[{{ title }}|{{ body }}]{% endshow_repeatable %}{% endpages %}",
        );

        // what the legacy notation puts out: whatever is stored
        self::assertSame(
            'T=[Erste <b>News</b>] TE=[Tom &amp; Jerry <i>kursiv</i>] TX=[<p>Rich <strong>eins</strong></p>] H=[<iframe src="about:blank"></iframe>] R=[Bild &lt;eins&gt;&lt;/eins&gt;|<p>B1</p>]',
            $this->legacy('esc/fields'),
        );
        self::assertSame(
            'T=[Erste &lt;b&gt;News&lt;/b&gt;] '                       // text: encoded
            . 'TE=[Tom &amp; Jerry &lt;i&gt;kursiv&lt;/i&gt;] '          // the stored entity is not encoded twice
            . 'TX=[<p>Rich <strong>eins</strong></p>] '                  // richtext: as it is
            . 'H=[&lt;iframe src=&quot;about:blank&quot;&gt;&lt;/iframe&gt;] ' // a textarea is text, whatever it holds
            . 'HR=[<iframe src="about:blank"></iframe>] '                // unless the author says so
            . 'R=[Bild &lt;eins&gt;&lt;/eins&gt;|<p>B1</p>]',            // the same inside a repeatable region
            $this->twig('esc/fields'),
        );
    }

    public function testWhatAVisitorSendsNeverBecomesMarkup(): void
    {
        $this->pair('esc/input', null, <<<'TPL'
            G=[{{ gpc('q', method='get') }}] {% set g = gpc('q', method='get') %}G2=[{{ g }}] U=[{{ g|upper }}] A=[<a title="{{ g }}">x</a>]
            TPL);

        $html = $this->twig('esc/input', 'q=' . rawurlencode('<script>alert(1)</script> & "y" {{ 7*7 }}'));

        self::assertStringNotContainsString('<script', strtolower($html));
        self::assertStringContainsString('G=[&lt;script&gt;alert(1)&lt;/script&gt; &amp; &quot;y&quot; {{ 7*7 }}]', $html, 'encoded once, and not run as a template');
        self::assertStringContainsString('G2=[&lt;script&gt;alert(1)&lt;/script&gt; &amp; &quot;y&quot; {{ 7*7 }}]', $html);
        self::assertStringContainsString('A=[<a title="&lt;script&gt;alert(1)&lt;/script&gt; &amp; &quot;y&quot; {{ 7*7 }}">x</a>]', $html);
        self::assertStringNotContainsString('49', $html);
    }

    public function testTheMarkTravelsWithSetAndIsLostWhenTheValueIsChanged(): void
    {
        $this->pair('esc/set', null, <<<'TPL'
            {% pages masterpage='news.php' page_name='erste' %}{% set t = k_page_title %}{% set r = text %}{% set mixed = text ~ k_page_title %}{% set up = text|upper %}{% endpages %}
            T=[{{ t }}] R=[{{ r }}] MIXED=[{{ mixed }}] UP=[{{ up }}]
            {% set built %}<em>{{ t }}</em>{% endset %}BUILT=[{{ built }}] LIT=[{{ '<u>literal</u>' }}] RAW=[{{ t|raw }}]
            E=[{{ t|e }}] ATTR=[{{ t|e('html_attr') }}] JS=[{{ t|e('js') }}] URL=[{{ t|url_encode }}]
            TPL);

        self::assertSame(
            'T=[Erste &lt;b&gt;News&lt;/b&gt;] R=[<p>Rich <strong>eins</strong></p>] '
            // a value that was computed is no longer the field's value: text
            . 'MIXED=[&lt;p&gt;Rich &lt;strong&gt;eins&lt;/strong&gt;&lt;/p&gt;Erste &lt;b&gt;News&lt;/b&gt;] UP=[&lt;P&gt;RICH &lt;STRONG&gt;EINS&lt;/STRONG&gt;&lt;/P&gt;] '
            . 'BUILT=[<em>Erste &lt;b&gt;News&lt;/b&gt;</em>] LIT=[<u>literal</u>] RAW=[Erste <b>News</b>] '
            . 'E=[Erste &lt;b&gt;News&lt;/b&gt;] '
            . 'ATTR=[Erste&#x20;&lt;b&gt;News&lt;&#x2F;b&gt;] JS=[Erste\u0020\u003Cb\u003ENews\u003C\/b\u003E] URL=[Erste%20%3Cb%3ENews%3C%2Fb%3E]',
            $this->twig('esc/set'),
        );
    }

    public function testTagOutputIsMarkupAndParametersArriveUnencoded(): void
    {
        $this->pair(
            'esc/tags',
            "<cms:pages " . self::PAGE . "><cms:capture into='c'><b><cms:show k_page_title /></b></cms:capture>C=[<cms:show c />] <cms:set s=\"<cms:show k_page_title />\" />S=[<cms:show s />] SHOW=[<cms:show \"<cms:show k_page_title />!\" />] <cms:pages masterpage='news.php' custom_field=\"kind=<cms:show kind />\">FOUND=<cms:show k_page_name /></cms:pages> EXC=[<cms:excerpt count='2'><cms:show text /></cms:excerpt>]</cms:pages>",
            "{% pages " . self::PAGE . " %}{% capture into='c' %}<b>{{ k_page_title|raw }}</b>{% endcapture %}C=[{{ c|raw }}] {{ cms_set(s=k_page_title) }}S=[{{ s|raw }}] SHOW=[{{ cms_show(k_page_title ~ '!') }}] {% pages masterpage='news.php' custom_field=('kind=' ~ kind) %}FOUND={{ k_page_name }}{% endpages %} EXC=[{% excerpt count=2 %}{{ text }}{% endexcerpt %}]{% endpages %}",
        );

        $html = $this->assertSameOutput('esc/tags');
        self::assertStringContainsString('SHOW=[Erste <b>News</b>!]', $html, 'the parameter reached the tag as it is stored');
        self::assertStringContainsString('FOUND=erste', $html);
        self::assertStringContainsString('EXC=[Rich eins]', $html);
    }

    public function testFormErrorsKeepTheirMarkup(): void
    {
        $form = <<<'TPL'
            <cms:form method='post' anchor='0'><cms:if k_error>ERR=[<cms:show k_error />] <cms:each k_error><li><cms:show item /></li></cms:each></cms:if><cms:input type='text' name='who' required='1' /><cms:input type='submit' name='go' value='Go' /></cms:form>
            TPL;
        $twig = <<<'TPL'
            {% form method='post' anchor=0 %}{% if k_error %}ERR=[{{ k_error }}] {% each k_error %}<li>{{ item }}</li>{% endeach %}{% endif %}{{ input(type='text', name='who', required=1) }}{{ input(type='submit', name='go', value='Go') }}{% endform %}
            TPL;
        $this->pair('esc/form', $form, $twig);

        $legacy = self::$site->post('eq.php?c=esc/form', ['who' => '', 'go' => 'Go', 'k_hid_kformname0' => 'kformname0']);
        $new = self::$site->post('eq.php?m=twig&c=esc/form', ['who' => '', 'go' => 'Go', 'k_hid_kformname0' => 'kformname0']);

        self::assertStringContainsString('<li><b>who:</b> Required field cannot be left empty</li>', $new->html());
        self::assertSame(
            preg_replace('~value="[0-9a-f]{20,}"|\?c=~', '', str_replace('?m=twig&amp;c=', '?c=', $legacy->html())),
            preg_replace('~value="[0-9a-f]{20,}"|\?c=~', '', str_replace(['?m=twig&amp;c=', '?m=twig&c='], '?c=', $new->html())),
        );
    }
}
