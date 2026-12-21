<?php

declare(strict_types=1);

namespace CouchCMS\Tests\Twig;

use CouchCMS\Tests\Support\TwigTestCase;

/**
 * Names that exist on both sides (`if`, `set`, `extends`, `block`, `include`, `date`, …) are Twig's in a
 * Twig file. Every Couch tag is also reachable with the `cms_` prefix.
 */
final class NamesTest extends TwigTestCase
{
    public function testThePrefixReachesTheCouchTagOfTheSameName(): void
    {
        $this->pair(
            'names/prefix',
            "<cms:pages masterpage='news.php' page_name='erste'><cms:date k_page_date format='d.m.Y' />|<cms:show k_page_name />|<cms:if k_page_name=='erste'>yes<cms:else />no</cms:if>|<cms:repeat '2'>r</cms:repeat></cms:pages>",
            "{% cms_pages masterpage='news.php' page_name='erste' %}{{ cms_date(k_page_date, format='d.m.Y') }}|{{ cms_show(k_page_name) }}|{% cms_if k_page_name == 'erste' %}yes{{ cms_else() }}no{% endcms_if %}|{% cms_repeat 2 %}r{% endcms_repeat %}{% endcms_pages %} twig:{{ k_page_date|date('Y') }} {{ date('2026-01-01')|date('d.m.') }}",
        );

        self::assertSame('01.01.2026|erste|yes|rr', $this->legacy('names/prefix'));
        self::assertSame('01.01.2026|erste|yes|rr twig:' . date('Y') . ' 01.01.', $this->twig('names/prefix'));
    }

    public function testCouchInheritanceIsAvailableWithThePrefix(): void
    {
        self::$site->write('couch/snippets/names/base.html', "<header><cms:block 'head'>default head</cms:block></header><main><cms:block 'main'>default main</cms:block></main><footer><cms:block 'foot'>default foot</cms:block></footer>");
        self::$site->write('names-legacy.php', "<?php require_once( 'couch/cms.php' ); ?><cms:extends 'names/base.html' /><cms:block 'main'>MAIN of <cms:show k_template_name /> (<cms:block_parent />)</cms:block><cms:block 'foot'>FOOT</cms:block><?php COUCH::invoke(); ?>");
        self::$site->write('names-twig.php', "<?php require_once( 'couch/cms.php' ); COUCH::render( 'names/child.twig' );\n");
        self::$site->write('couch/snippets/names/child.twig', <<<'TPL'
            {% cms_extends 'names/base.html' %}
              {% cms_block 'main' %}MAIN of {{ k_template_name }} ({{ block_parent() }}){% endcms_block %}
              {% cms_block 'foot' %}FOOT{% endcms_block %}
            {% endcms_extends %}
            TPL);
        self::$site->visitAsAdmin('names-legacy.php');
        self::$site->visitAsAdmin('names-twig.php');

        $expected = '<header>default head</header><main>MAIN of names-%s.php (default main)</main><footer>FOOT</footer>';
        self::assertSame(sprintf($expected, 'legacy'), self::clean(self::$site->get('names-legacy.php')));
        self::assertSame(sprintf($expected, 'twig'), self::clean(self::$site->get('names-twig.php')));
    }

    public function testTwigInheritanceIncludeAndMacrosWorkWithCouchTagsInside(): void
    {
        self::$site->write('couch/snippets/names/layout.twig', "<title>{% block title %}Default{% endblock %}</title><body>{% block body %}{% endblock %}</body>");
        self::$site->write('couch/snippets/names/item.twig', "<li>{{ k_page_name }}{% set seen = (seen ?: 0) + 1 %}</li>");
        self::$site->write('couch/snippets/names/macros.twig', "{% macro link(name) %}<a href=\"{{ link('news.php') }}\">{{ name|upper }}</a>{% endmacro %}");
        $this->pair('names/page', null, <<<'TPL'
            {% extends 'names/layout.twig' %}
            {% import 'names/macros.twig' as m %}
            {% block title %}{{ parent() }} - {{ k_template_name }}{% endblock %}
            {% block body %}<ul>{% pages masterpage='news.php' stop_before='2026-02-01' orderby='page_name' order='asc' limit=2 %}{% include 'names/item.twig' %}{% endpages %}</ul>{{ seen }} {{ m.link('news') }}{% endblock %}
            TPL);

        $html = $this->twig('names/page');
        self::assertStringContainsString('<title>Default - eq.php</title>', $html);
        self::assertStringContainsString('<ul><li>dritte</li><li>erste</li></ul>2 <a href="' . self::$site->url, $html);
        self::assertStringContainsString('news.php">NEWS</a>', $html);
    }
}
