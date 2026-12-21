<?php

declare(strict_types=1);

namespace CouchCMS\Tests\Twig;

use CouchCMS\Tests\Support\TwigTestCase;

/**
 * `config_list_view` and `config_form_view` store their content in the templates table; the admin panel
 * runs it in a later request and accepts only plain KNode objects. Twig inside these tags therefore has to
 * arrive as nodes that name a block of the Twig file.
 */
final class StoredPartsTest extends TwigTestCase
{
    public function testTwigInsideTheListConfigurationRunsInTheAdminPanel(): void
    {
        self::$site->write('stored.php', "<?php require_once( 'couch/cms.php' ); COUCH::render( 'stored/page.twig' );\n");
        self::$site->write('couch/snippets/stored/page.twig', <<<'TPL'
            {% template title='Stored' clonable=1 %}
              {{ editable(name='note', type='text') }}
              {% config_list_view %}
                {{ field('k_selector_checkbox') }}
                {% field 'k_page_title' header=('Ti' ~ 'tel') %}custom [{{ k_page_title }}] {{ note|upper }}{% endfield %}
                {{ field('k_actions') }}
              {% endconfig_list_view %}
            {% endtemplate %}
            BODY {{ k_template_name }}
            TPL);

        $page = self::$site->visitAsAdmin('stored.php');
        self::assertStringContainsString('BODY stored.php', $page->body);

        $this->pair('stored/seed', "<cms:db_persist _masterpage='stored.php' _mode='create' _invalidate_cache='0' k_page_title='Stored <i>Eins</i>' k_page_name='eins' k_publish_date='2026-01-01 10:00:00' note='notiz mehr'><cms:if k_error>SEED-ERROR <cms:show k_error /></cms:if></cms:db_persist>done", null);
        self::assertSame('done', $this->legacy('stored/seed', '', true));

        // what was stored is plain data: nothing but KNode objects
        $config = self::$site->value("SELECT config_list FROM couch_templates WHERE name = 'stored.php'");
        $serialized = (string) base64_decode($config, true);
        self::assertNotSame('', $serialized);
        preg_match_all('/O:\d+:"([^"]+)"/', $serialized, $classes);
        self::assertSame(['KNode'], array_values(array_unique($classes[1])));
        self::assertStringContainsString('twig_part', $serialized);
        self::assertStringNotContainsString('Closure', $serialized);

        // a later request of the admin panel runs the stored parts
        $list = self::$site->get('couch/?o=stored.php&q=list', true);
        self::assertSame(200, $list->status);
        self::assertStringContainsString('custom [Stored &lt;i&gt;Eins&lt;/i&gt;] NOTIZ MEHR', $list->html());
        self::assertStringContainsString('Titel', $list->body);
    }

    public function testTagsBehindTwigLogicInsideAStoringTagAreStoredToo(): void
    {
        self::$site->write('stored3.php', "<?php require_once( 'couch/cms.php' ); COUCH::render( 'stored/page3.twig' );\n");
        self::$site->write('couch/snippets/stored/page3.twig', <<<'TPL'
            {% template title='Stored3' clonable=1 %}
              {% config_list_view %}
                {% for name in ['k_selector_checkbox', 'k_page_title'] %}
                  {% if name == 'k_page_title' %}
                    {% field name header='Seite' %}via loop [{{ k_page_name }}]{% endfield %}
                  {% else %}
                    {{ field(name) }}
                  {% endif %}
                {% endfor %}
              {% endconfig_list_view %}
              {% config_form_view %}
                {% field 'k_page_name' %}<i>NAME-FIELD {{ k_template_name }}</i>{% endfield %}
                {% script %}window.storedScript = "{{ k_template_name }}";{% endscript %}
                {% style %}.stored-style-{{ k_template_id }} { color: red; }{% endstyle %}
                {% html %}<div id="stored-html">{{ 'form of ' ~ k_template_name }}</div>{% endhtml %}
              {% endconfig_form_view %}
            {% endtemplate %}
            TPL);

        self::assertSame(200, self::$site->visitAsAdmin('stored3.php')->status);

        foreach (['config_list', 'config_form'] as $column) {
            $config = self::$site->value("SELECT {$column} FROM couch_templates WHERE name = 'stored3.php'");
            $serialized = (string) base64_decode($config, true);
            preg_match_all('/O:\d+:"([^"]+)"/', $serialized, $classes);
            self::assertSame(['KNode'], array_values(array_unique($classes[1])), $column);
            self::assertIsArray(unserialize($serialized, ['allowed_classes' => false]), $column);
        }

        $list = self::$site->get('couch/?o=stored3.php&q=list', true);
        self::assertStringContainsString('via loop [default-page-for-stored3-php', $list->html());
        self::assertStringContainsString('Seite', $list->body);

        // the form of a new page, reached through the list's "add new" link
        self::assertSame(1, preg_match('~href="([^"]*o=stored3\.php&(?:amp;)?q=create[^"]*)"~', $list->body, $m), 'no link to create a page');
        $form = self::$site->get(substr(html_entity_decode($m[1] ?? ''), strlen(self::$site->url)), true);
        self::assertSame(200, $form->status);
        self::assertStringContainsString('<i>NAME-FIELD stored3.php</i>', $form->body);
        self::assertStringContainsString('window.storedScript = "stored3.php";', $form->body);
        self::assertMatchesRegularExpression('/\.stored-style-\d+ \{ color: red; \}/', $form->body);
        self::assertStringContainsString('<div id="stored-html">form of stored3.php</div>', $form->body);
    }

    public function testAChangedTemplateAsksForARefreshInsteadOfRunningTheWrongPart(): void
    {
        self::$site->write('stored2.php', "<?php require_once( 'couch/cms.php' ); COUCH::render( 'stored/page2.twig' );\n");
        $template = <<<'TPL'
            {% template title='Stored2' clonable=1 %}
              {% config_list_view %}
                {% field 'k_page_title' %}MARK-XXX {{ k_page_title }}{% endfield %}
              {% endconfig_list_view %}
            {% endtemplate %}
            TPL;
        self::$site->write('couch/snippets/stored/page2.twig', str_replace('XXX', 'ONE', $template));
        self::$site->visitAsAdmin('stored2.php');
        self::assertStringContainsString('MARK-ONE', self::$site->get('couch/?o=stored2.php&q=list', true)->body);

        // the file changes, but nobody has opened the page as super-admin yet
        self::$site->write('couch/snippets/stored/page2.twig', str_replace('XXX', 'TWO', $template) . "\nmore");
        $stale = self::$site->get('couch/?o=stored2.php&q=list', true)->body;
        self::assertStringNotContainsString('MARK-ONE', $stale);
        self::assertStringContainsString('open the template in the browser as super-admin', $stale);

        self::$site->visitAsAdmin('stored2.php');
        self::assertStringContainsString('MARK-TWO', self::$site->get('couch/?o=stored2.php&q=list', true)->body);
    }

    public function testTemplateDefinitionsInTwigCreateTheSameFieldsAsTheLegacyNotation(): void
    {
        self::$site->write('def-legacy.php', <<<'TPL'
            <?php require_once( 'couch/cms.php' ); ?>
            <cms:template title='Def' clonable='1'>
              <cms:folder name="aktuelles" title="Aktuelles" weight="50"/>
              <cms:config_list_view exclude='default' searchable='1' orderby='weight' order='desc' limit='50'>
                <cms:field 'k_selector_checkbox' />
                <cms:field 'k_page_title' />
                <cms:field 'k_actions' />
              </cms:config_list_view>
              <cms:editable name="group_news" label="News" type="group" collapsed="1" order="90">
                <cms:editable name='text' label='Fliesstext' type='richtext' required='1' order='100'/>
                <cms:repeatable name='images' label='Fotos' stacked_layout='1' order='300'>
                  <cms:editable name='image' label='Foto' type='image' show_preview='1' preview_width='300' order='100'/>
                  <cms:editable name='title' label='Foto Titel' type="text" order='200'/>
                </cms:repeatable>
              </cms:editable>
              <cms:editable name='kind' label='Art' type='dropdown' opt_values='Eins=1|Zwei=2' order='400'/>
            </cms:template>
            <?php COUCH::invoke(); ?>
            TPL);
        self::$site->write('def-twig.php', "<?php require_once( 'couch/cms.php' ); COUCH::render( 'stored/def.twig' );\n");
        self::$site->write('couch/snippets/stored/def.twig', <<<'TPL'
            {% template title='Def' clonable=1 %}
              {{ folder(name='aktuelles', title='Aktuelles', weight=50) }}
              {% config_list_view exclude='default' searchable=1 orderby='weight' order='desc' limit=50 %}
                {{ field('k_selector_checkbox') }}
                {{ field('k_page_title') }}
                {{ field('k_actions') }}
              {% endconfig_list_view %}
              {% editable name='group_news' label='News' type='group' collapsed=1 order=90 %}
                {{ editable(name='text', label='Fliesstext', type='richtext', required=1, order=100) }}
                {% repeatable name='images' label='Fotos' stacked_layout=1 order=300 %}
                  {{ editable(name='image', label='Foto', type='image', show_preview=1, preview_width=300, order=100) }}
                  {{ editable(name='title', label='Foto Titel', type='text', order=200) }}
                {% endrepeatable %}
              {% endeditable %}
              {{ editable(name='kind', label='Art', type='dropdown', opt_values='Eins=1|Zwei=2', order=400) }}
            {% endtemplate %}
            TPL);
        self::$site->visitAsAdmin('def-legacy.php');
        self::$site->visitAsAdmin('def-twig.php');

        $pdo = self::$site->pdo();
        $rows = static function (string $sql, string $template) use ($pdo): array {
            $statement = $pdo->prepare($sql);
            $statement->execute([$template]);
            $rows = $statement->fetchAll();
            foreach ($rows as &$row) {
                unset($row['id'], $row['template_id'], $row['name_of_template']);
                // whitespace between the child tags of a group ends up in its default value
                if (($row['k_type'] ?? '') === 'group') {
                    $row['default_data'] = trim((string) $row['default_data']);
                }
            }

            return $rows;
        };

        $fields = 'SELECT f.* FROM couch_fields f JOIN couch_templates t ON t.id = f.template_id WHERE t.name = ? ORDER BY f.k_order, f.name';
        self::assertCount(4, $rows($fields, 'def-legacy.php'));
        self::assertSame($rows($fields, 'def-legacy.php'), $rows($fields, 'def-twig.php'));

        $folders = 'SELECT fo.name, fo.title, fo.weight FROM couch_folders fo JOIN couch_templates t ON t.id = fo.template_id WHERE t.name = ? ORDER BY fo.name';
        self::assertSame($rows($folders, 'def-legacy.php'), $rows($folders, 'def-twig.php'));

        $template = 'SELECT clonable, config_list, config_form, title FROM couch_templates t WHERE t.name = ?';
        self::assertSame($rows($template, 'def-legacy.php'), $rows($template, 'def-twig.php'));
    }
}
