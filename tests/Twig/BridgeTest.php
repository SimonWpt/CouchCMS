<?php

declare(strict_types=1);

namespace CouchCMS\Tests\Twig;

use CouchCMS\Tests\Support\TwigTestCase;

/** Couch tags in a Twig file run on the unchanged tag implementations and produce what the legacy notation does. */
final class BridgeTest extends TwigTestCase
{
    public function testListOfPagesWithConditionsAndRepeatableRows(): void
    {
        $this->pair(
            'bridge/list',
            <<<'TPL'
                <ul>
                <cms:pages masterpage='news.php' stop_before='2026-02-01' orderby='page_name' order='asc' limit='2' paginate='1'>
                  <li class="<cms:if k_count=='1'>first<cms:else />other</cms:if>">
                    <a href="<cms:show k_page_link />"><cms:show k_page_name /></a> <cms:date k_page_date format='Y' />
                    <cms:show_repeatable 'images' startcount='1'>[<cms:show k_count />/<cms:show k_total_rows />|<cms:show body />]</cms:show_repeatable>
                    <cms:if kind=='2'>kind two<cms:else_if kind=='1' />kind one<cms:else />no kind</cms:if>
                  </li>
                  <cms:if k_paginated_bottom><cms:paginator /></cms:if>
                </cms:pages>
                </ul>
                TPL,
            <<<'TPL'
                <ul>
                {% pages masterpage='news.php' stop_before='2026-02-01' orderby='page_name' order='asc' limit=2 paginate=1 %}
                  <li class="{% if k_count == 1 %}first{% else %}other{% endif %}">
                    <a href="{{ k_page_link }}">{{ k_page_name }}</a> {{ k_page_date|date('Y') }}
                    {% show_repeatable 'images' startcount=1 %}[{{ k_count }}/{{ k_total_rows }}|{{ body }}]{% endshow_repeatable %}
                    {% if kind == 2 %}kind two{% elseif kind == 1 %}kind one{% else %}no kind{% endif %}
                  </li>
                  {% if k_paginated_bottom %}{{ paginator() }}{% endif %}
                {% endpages %}
                </ul>
                TPL,
        );

        $html = $this->assertSameOutput('bridge/list');
        self::assertStringContainsString('<li class="first">', $html);
        self::assertStringContainsString('[1/2|<p>B1</p>][2/2|<p>B2</p>]', $html);
        self::assertStringContainsString('kind one', $html);
    }

    public function testTagsWithoutContentAreFunctionsAndTakeExpressions(): void
    {
        $this->pair(
            'bridge/functions',
            <<<'TPL'
                LINK=<cms:link 'news.php' /> ADD=<cms:add '2' '3' /> MUL=<cms:mul "<cms:add '2' '3' />" '4' />
                <cms:pages masterpage='news.php' stop_before='2026-02-01' orderby='page_name' order='asc' limit='1'>EXC=<cms:excerpt count='2' truncate_chars='1'><cms:show k_page_name /></cms:excerpt> DATE=<cms:date k_page_date format='Y-m' /></cms:pages>
                TPL,
            <<<'TPL'
                LINK={{ link('news.php') }} ADD={{ add('2', '3') }} MUL={{ mul(add('2', '3'), 4) -}}
                {% pages masterpage='news.php' stop_before='2026-02-01' orderby='page_name' order='asc' limit=1 %}EXC={% excerpt count=2 truncate_chars=1 %}{{ k_page_name }}{% endexcerpt %} DATE={{ cms_date(k_page_date, format='Y-m') }}{% endpages %}
                TPL,
        );

        $html = $this->assertSameOutput('bridge/functions');
        self::assertStringContainsString('ADD=5 MUL=20', $html);
    }

    public function testCaptureRepeatEachFuncAndCall(): void
    {
        $this->pair(
            'bridge/blocks',
            <<<'TPL'
                <cms:capture into='cap'>captured <cms:show k_template_name /></cms:capture>CAP=[<cms:show cap />]
                <cms:repeat '3'>r<cms:show k_count />,</cms:repeat>
                <cms:each 'a|b|c' as='letter'><cms:show letter />;</cms:each>
                <cms:func 'card' title='' note='none'><div><cms:show title />/<cms:show note /></div></cms:func>
                <cms:call 'card' title='Hallo' /><cms:call 'card' title='Zwei' note='mit Notiz' />
                TPL,
            <<<'TPL'
                {% capture into='cap' %}captured {{ k_template_name }}{% endcapture %}CAP=[{{ cap }}]
                {% repeat 3 %}r{{ k_count }},{% endrepeat %}
                {% each 'a|b|c' as='letter' %}{{ letter }};{% endeach %}
                {% func 'card' title='' note='none' %}<div>{{ title }}/{{ note }}</div>{% endfunc %}
                {{ call('card', title='Hallo') }}{{ call('card', title='Zwei', note='mit Notiz') }}
                TPL,
        );

        $html = $this->assertSameOutput('bridge/blocks');
        self::assertStringContainsString('CAP=[captured eq.php]', $html);
        self::assertStringContainsString('<div>Zwei/mit Notiz</div>', $html);
    }

    public function testOldAndNewFilesCanEmbedEachOther(): void
    {
        self::$site->write('couch/snippets/bridge/old-part.html', "OLD sees [<cms:show from_twig />]<cms:set from_old='set by old' />");
        self::$site->write('couch/snippets/bridge/new-part.twig', "NEW sees [{{ from_old }}]{% set from_new = 'set by new' %}");
        $this->pair(
            'bridge/mix',
            "<cms:set from_old='set by old' /><cms:twig 'bridge/new-part.twig' /> BACK=[<cms:show from_new />]",
            "{% set from_twig = 'set by twig' %}{{ embed('bridge/old-part.html') }} BACK=[{{ from_old }}] {{ embed('bridge/new-part.twig') }} BACK=[{{ from_new }}]",
        );

        self::assertSame('NEW sees [set by old] BACK=[set by new]', $this->legacy('bridge/mix'));
        self::assertSame('OLD sees [set by twig] BACK=[set by old] NEW sees [set by old] BACK=[set by new]', $this->twig('bridge/mix'));
    }

    public function testNativeTwigWorksAroundCouchTags(): void
    {
        $this->pair('bridge/native', null, <<<'TPL'
            {% for n in 1..3 %}{% repeat n %}{{ n }}{% endrepeat %} {% endfor %}
            {% macro badge(text) %}<b>{{ text|upper }}</b>{% endmacro %}{{ _self.badge(k_template_name) }}
            {% verbatim %}{{ not twig }}{% endverbatim %} {{ ('a' ~ 'b')|length }}
            {# a comment #}
            TPL);

        self::assertSame('1 22 333 <b>EQ.PHP</b> {{ not twig }} 2', $this->twig('bridge/native'));
    }

    public function testWhatATagReturnsCanBeComparedAndTested(): void
    {
        // "0", "" and numbers keep their meaning; only a result with markup in it is handed over as HTML
        $this->pair('bridge/results', null, <<<'TPL'
            {% set three = add(1, 2) %}
            A=[{% if add(1, 2) > 2 %}gt{% else %}le{% endif %}]
            B=[{{ not_empty(nix) ? 'yes' : 'no' }}|{{ not not_empty(nix) ? 'not' : 'is' }}|{{ not_empty(nix) == '0' ? 'zero' : 'other' }}]
            C=[{% if three == 3 and not not_empty(nix) %}ok{% endif %}|{{ three + 1 }}]
            D=[{% set shown %}{{ show('<b>x</b>') }}{% endset %}{{ shown }}]
            TPL);

        self::assertSame('A=[gt] B=[no|not|zero] C=[ok|4] D=[<b>x</b>]', $this->twig('bridge/results'));
    }

    public function testAMacroImportedInsideATagIsKnownBehindAnEmbeddedFile(): void
    {
        self::$site->write('couch/snippets/bridge/hi.twig', '{% macro hi(name) %}hi {{ name }}{% endmacro %}');
        self::$site->write('couch/snippets/bridge/part.twig', 'PART');
        $this->pair('bridge/import', null, "{% set things = ['x'] %}{% each things %}{% import 'bridge/hi.twig' as m %}{{ m.hi('a') }} {{ embed('bridge/part.twig') }} {{ m.hi('b') }}{% endeach %}");

        self::assertSame('hi a PART hi b', $this->twig('bridge/import'));
    }

    public function testContinueInAnEmbeddedFileEndsThePassAtOnce(): void
    {
        self::$site->write('couch/snippets/bridge/skip.twig', 'skip {{ continue() }}');
        $this->pair('bridge/continue', null, "{% set things = ['a', 'b', 'c'] %}{% each things as='item' %}{% cms_if item == 'b' %}{{ embed('bridge/skip.twig') }}<li>{{ item }}</li>{{ cms_else() }}[{{ item }}]{% endcms_if %}{% endeach %}");

        self::assertSame('[a]skip [c]', $this->twig('bridge/continue'));
    }
}
