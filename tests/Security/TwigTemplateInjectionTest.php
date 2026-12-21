<?php

declare(strict_types=1);

namespace CouchCMS\Tests\Security;

use CouchCMS\Tests\Support\TwigTestCase;

/**
 * Twig templates are files written by the site's developer. Nothing an editor or a visitor can enter -
 * field content, the query string, a comment - is ever read as a template, and a template cannot load
 * anything but the .twig files of the snippets folder.
 */
final class TwigTemplateInjectionTest extends TwigTestCase
{
    private const string PAYLOAD = "{{ 7*7 }} {% include 'sec/secret.twig' %} {{ source('sec/secret.twig') }} {{ constant('K_DB_PASSWORD') }} <script>alert(1)</script>";

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        self::$site->write('couch/snippets/sec/secret.twig', 'INCLUDED-SECRET');
        self::$site->write('sec-data.php', <<<'TPL'
            <?php require_once( 'couch/cms.php' ); ?>
            <cms:template title='SecData' clonable='1' commentable='1'>
                <cms:editable name='plain' type='text' />
                <cms:editable name='area' type='textarea' no_xss_check='1' />
                <cms:editable name='rich' type='richtext' />
            </cms:template>
            <cms:if k_is_page>
                <cms:form method='post' anchor='0'>
                    <cms:if k_success><cms:process_comment /><cms:if k_process_comment_error>COMMENT-FAILED <cms:show k_process_comment_error /></cms:if></cms:if>
                    <cms:input type='text' name='k_author' /><cms:input type='text' name='k_email' /><cms:input type='textarea' name='k_comment' />
                </cms:form>
            </cms:if>
            <?php COUCH::invoke(); ?>
            TPL);
        self::$site->visitAsAdmin('sec-data.php');
    }

    public function testFieldContentIsShownAndNeverRunAsATemplate(): void
    {
        self::$site->write('couch/snippets/sec/seed.html', "<cms:db_persist _masterpage='sec-data.php' _mode='create' _invalidate_cache='0' k_page_title=payload k_page_name='payload' k_publish_date='2026-01-01 10:00:00' plain=payload area=payload rich=payload><cms:if k_error>SEED-ERROR <cms:show k_error /></cms:if></cms:db_persist>done");
        self::$site->write('couch/snippets/sec/seed-run.twig', "{% set payload = gpc('payload', method='post')|raw %}");
        // the payload reaches the fields through a legacy snippet, as an editor's input would
        self::$site->write('couch/snippets/sec/seed-outer.html', "<cms:capture into='payload'>" . str_replace(['<script>', '</script>'], ['&lt;script&gt;', '&lt;/script&gt;'], self::PAYLOAD) . "</cms:capture><cms:embed 'sec/seed.html' />");
        self::assertSame('done', $this->legacy('sec/seed-outer', '', true));

        $this->pair('sec/fields', null, "{% pages masterpage='sec-data.php' page_name='payload' %}T=[{{ k_page_title }}] P=[{{ plain }}] A=[{{ area }}] R=[{{ rich }}] RAW=[{{ plain|raw }}] UP=[{{ area|upper }}]{% set copy = area %}{% endpages %} C=[{{ copy }}]");
        $html = $this->twig('sec/fields');

        self::assertStringContainsString('T=[{{ 7*7 }} {% include', $html);
        self::assertStringContainsString('P=[{{ 7*7 }} {% include', $html);
        self::assertStringContainsString('A=[{{ 7*7 }} {% include', $html);
        self::assertStringContainsString('R=[{{ 7*7 }} {% include', $html);
        self::assertStringContainsString('RAW=[{{ 7*7 }} {% include', $html);
        self::assertStringContainsString('UP=[{{ 7*7 }} {% INCLUDE', $html);
        self::assertStringContainsString('C=[{{ 7*7 }} {% include', $html);
        $this->assertNothingRan($html);
    }

    public function testTheQueryStringIsShownAndNeverRunAsATemplate(): void
    {
        $this->pair('sec/query', null, "Q=[{{ gpc('q', method='get') }}] {% set q = gpc('q', method='get') %}S=[{{ q }}] R=[{{ q|raw }}] E=[{{ embed('sec/echo.twig') }}]");
        self::$site->write('couch/snippets/sec/echo.twig', "{{ q }}");

        $html = $this->twig('sec/query', 'q=' . rawurlencode(self::PAYLOAD));

        self::assertSame(4, substr_count($html, '{{ 7*7 }} {% include'));
        $this->assertNothingRan($html);
    }

    public function testACommentIsShownAndNeverRunAsATemplate(): void
    {
        $id = (int) self::$site->value("SELECT p.id FROM couch_pages p JOIN couch_templates t ON t.id = p.template_id WHERE t.name = 'sec-data.php' ORDER BY p.id LIMIT 1");
        $posted = self::$site->post('sec-data.php?p=' . $id, [
            'k_author' => 'Eve',
            'k_email' => 'eve@example.org',
            'k_comment' => self::PAYLOAD . ' <b>bold</b>',
            'k_hid_kformname0' => 'kformname0',
        ], true);
        self::assertStringContainsString('#comment-', $posted->url, 'a stored comment redirects to itself');

        $this->pair('sec/comments', null, "{% comments masterpage='sec-data.php' %}C=[{{ k_comment }}] BY=[{{ k_comment_author }}]{% endcomments %}");
        $html = $this->twig('sec/comments');

        self::assertStringContainsString('C=[{{ 7*7 }} {% include', $html);
        self::assertStringContainsString('<b>bold</b>', $html, 'the tags a comment may use are kept');
        self::assertStringContainsString('BY=[admin]', $html);
        $this->assertNothingRan($html);
    }

    public function testATemplateCannotBeBuiltFromAString(): void
    {
        foreach (["{{ include(template_from_string('{{ 7*7 }}')) }}", "{{ template_from_string('x') }}"] as $i => $attempt) {
            $this->pair('sec/string' . $i, null, 'BEFORE ' . $attempt);

            $html = $this->twig('sec/string' . $i, '', true);
            self::assertStringContainsString('Unknown &quot;template_from_string&quot; function', $html);
            self::assertStringNotContainsString('49', $html);
        }
        self::$site->phpErrors();
    }

    public function testSourceAndIncludeReachOnlyTwigFilesOfTheSnippetsFolder(): void
    {
        foreach (["{{ source('../config.php') }}", "{{ source('../config.php', true) }}", "{{ include('../config.php', ignore_missing=true) }}", "{{ source('sec/../../config.php') }}", "{% include ['../config.php', '/etc/hostname'] ignore missing %}"] as $i => $attempt) {
            $this->pair('sec/source' . $i, null, 'BEFORE[' . $attempt . ']AFTER');

            $html = $this->twig('sec/source' . $i, '', true);
            self::assertStringNotContainsString('K_DB_', $html, $attempt);
            self::assertStringNotContainsString('define(', $html, $attempt);
            self::assertTrue(str_contains($html, 'ERROR: Twig:') || $html === 'BEFORE[]AFTER', $attempt . ' => ' . $html);
        }
        self::$site->phpErrors();
    }

    private function assertNothingRan(string $html): void
    {
        self::assertStringNotContainsString('49', $html);
        self::assertStringNotContainsString('INCLUDED-SECRET', $html);
        self::assertStringNotContainsString('<script', strtolower($html));
        self::assertStringContainsString("{{ constant(&#039;K_DB_PASSWORD&#039;) }}", $html);
    }
}
