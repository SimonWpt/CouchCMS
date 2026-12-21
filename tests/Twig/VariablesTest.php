<?php

declare(strict_types=1);

namespace CouchCMS\Tests\Twig;

use CouchCMS\Tests\Support\TwigTestCase;

/**
 * Variables in a Twig file behave like variables in PHP: what is set stays set until the end of the
 * request, and an embedded file shares them.
 */
final class VariablesTest extends TwigTestCase
{
    private const string PAGES = "masterpage='news.php' stop_before='2026-02-01' orderby='page_name' order='asc'";

    public function testAValueSetInsideATagSurvivesTheTag(): void
    {
        $this->pair(
            'vars/survive',
            "<cms:pages " . self::PAGES . "><cms:set last=k_page_name /><cms:set last_global=k_page_name 'global' /></cms:pages>LAST=[<cms:show last />] GLOBAL=[<cms:show last_global />]",
            "{% pages " . self::PAGES . " %}{% set last = k_page_name %}{% endpages %}LAST=[{{ last }}]",
        );

        self::assertSame('LAST=[] GLOBAL=[zweite]', $this->legacy('vars/survive'), 'the legacy rule this replaces');
        self::assertSame('LAST=[zweite]', $this->twig('vars/survive'));
    }

    public function testAValueSetInAnEmbeddedFileInsideALoopSurvives(): void
    {
        self::$site->write('couch/snippets/vars/inner.twig', "{% set from_inner = 'inner saw ' ~ k_page_name %}{% set counter = (counter ?: 0) + 1 %}");
        $this->pair('vars/embedded', null, "{% pages " . self::PAGES . " %}{{ embed('vars/inner.twig') }}{% endpages %}[{{ from_inner }}] COUNT={{ counter }}");

        self::assertSame('[inner saw zweite] COUNT=3', $this->twig('vars/embedded'));
    }

    public function testANameTheLoopProvidesCanBeOverwrittenAndIsProvidedAgainOnTheNextRound(): void
    {
        $this->pair('vars/shadow', null, "{% pages " . self::PAGES . " %}[{{ k_page_name }}:{% set k_page_name = 'X' ~ k_count %}{{ k_page_name }}]{% endpages %} AFTER={{ k_page_name }}");

        self::assertSame('[dritte:X1][erste:X2][zweite:X3] AFTER=X3', $this->twig('vars/shadow'));
    }

    public function testBothFormsOfSetAndWhatIsDefined(): void
    {
        $this->pair('vars/forms', null, <<<'TPL'
            {% set plain = 'a' ~ 'b' %}{% set block %}<i>{{ plain }}</i>{% endset %}[{{ plain }}][{{ block }}]
            {% if k_template_name is defined %}couch-defined{% endif %} {% if nope is defined %}wrong{% else %}undefined{% endif %} {% for i in 1..2 %}{% if i is defined %}L{{ i }}{% endif %}{% endfor %} {{ nope ?? 'dflt' }} {{ nope ?: 'elvis' }} {{ k_template_name ?? 'x' }} {{ plain|default('d') }} {{ nope|default('d') }}
            {% for k_template_name in ['twig wins'] %}{{ k_template_name }}{% endfor %} {{ k_template_name }}
            TPL);

        self::assertSame('[ab][<i>ab</i>] couch-defined undefined L1L2 dflt elvis eq.php ab d twig wins eq.php', $this->twig('vars/forms'));
    }

    public function testArraysDottedNamesAndNamesWithAHyphen(): void
    {
        self::$site->write('couch/snippets/vars/legacy-reader.html', "legacy reads [<cms:show my-var />][<cms:show conf.b />]");
        $this->pair('vars/names', null, <<<'TPL'
            {% set conf = {a: 1, list: ['x']} %}{% do set_var('conf.b', 'bee') %}{% do set_var('conf.list.', 'y') %}
            {{ conf.a }}/{{ conf.b }}/{{ conf.list|join(',') }}/{{ var('conf.b') }}
            {% do set_var('my-var', 'hyphen') %}{{ var('my-var') }} {{ embed('vars/legacy-reader.html') }}
            {% each conf.list as='entry' %}<{{ entry }}>{% endeach %}
            TPL);

        self::assertSame('1/bee/x,y/bee hyphen legacy reads [hyphen][bee] <x><y>', $this->twig('vars/names'));
    }

    public function testALegacySnippetKeepsItsOwnRuleAndSeesWhatTwigSet(): void
    {
        self::$site->write('couch/snippets/vars/legacy-inner.html', "<cms:set by_legacy='L' />(<cms:show by_twig />)");
        $this->pair('vars/legacy', null, "{% set by_twig = 'T' %}{% pages " . self::PAGES . " limit=1 %}{{ embed('vars/legacy-inner.html') }}in=[{{ by_legacy }}]{% endpages %} out=[{{ by_legacy }}]");

        self::assertSame('(T)in=[L] out=[]', $this->twig('vars/legacy'));
    }

    public function testSetInsideAFunctionBodyIsValidAfterTheCall(): void
    {
        $this->pair(
            'vars/func',
            "<cms:func 'f'><cms:set from_func='F' /></cms:func><cms:call 'f' />[<cms:show from_func />]",
            "{% func 'f' %}{% set from_func = 'F' %}{% endfunc %}{{ call('f') }}[{{ from_func }}]",
        );

        self::assertSame('[]', $this->legacy('vars/func'));
        self::assertSame('[F]', $this->twig('vars/func'));
    }

    public function testTwigLoopVariablesCanBeHandedToTagsAndWhileLoopsWork(): void
    {
        $this->pair('vars/loopvar', null, <<<'TPL'
            {% for name in ['erste', 'zweite'] %}{% pages masterpage='news.php' page_name=name %}{{ k_page_name }}={{ name }};{% endpages %}{% endfor %}
            {% set n = 0 %}{% while n < 3 %}{% set n = n + 1 %}w{{ n }}{% endwhile %} {{ n }}
            TPL);

        self::assertSame('erste=erste;zweite=zweite;w1w2w3 3', $this->twig('vars/loopvar'));
    }
}
