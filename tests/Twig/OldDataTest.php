<?php

declare(strict_types=1);

namespace CouchCMS\Tests\Twig;

use CouchCMS\Tests\Support\TwigTestCase;
use PDO;

/**
 * Data that a site brings along from before: rows of a repeatable region saved before a column was
 * added, pages whose menu text and templates whose parameters are NULL (as the MySQL schema left them),
 * tiles with a list view of their own. The front end, the edit form of the admin panel, saving that form
 * and the generator of the .htaccess file handle them without a PHP warning (tearDown checks the log
 * after every test).
 */
final class OldDataTest extends TwigTestCase
{
    private const string TEMPLATE = <<<'TPL'
        <?php require_once( 'couch/cms.php' ); ?>
        <cms:template title='OldData' clonable='1' nested_pages='1'>
            <cms:repeatable name='zeilen'>
                <cms:editable name='titel' type='text' />%s
            </cms:repeatable>
            <cms:mosaic name='inhalt'>
                <cms:tile name='altabsatz'>
                    <cms:config_list_view><cms:field 'k_content'>LISTE <cms:show absatz_text /></cms:field></cms:config_list_view>
                    <cms:editable name='absatz_text' type='text' />
                </cms:tile>
            </cms:mosaic>
        </cms:template>
        <cms:if k_is_page>ROWS=[<cms:show_repeatable 'zeilen'><cms:show titel />/<cms:show neu />;</cms:show_repeatable>]
        TILES=[<cms:show_mosaic 'inhalt' render_content='1'><cms:show k_content /></cms:show_mosaic>]
        MENU=[<cms:nested_pages masterpage='olddata.php'><cms:show k_menu_title />;</cms:nested_pages>]</cms:if>
        <?php COUCH::invoke(); ?>
        TPL;

    private static string $id = '';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        $site = self::$site;

        // the rows are saved while the repeatable region has one column ...
        $site->write('olddata.php', sprintf(self::TEMPLATE, ''));
        $site->visitAsAdmin('olddata.php');
        $tile = $site->value("SELECT name FROM couch_templates WHERE type = 'tile' AND name LIKE '%!_altabsatz' ESCAPE '!'");
        self::assertNotSame('', $tile);
        $site->write('couch/snippets/olddata/seed.html', <<<'TPL'
            <cms:set tile="<cms:gpc 'tile' method='get' />" />
            <cms:db_persist _masterpage=tile _mode='create' _invalidate_cache='0' k_page_title='Kachel' absatz_text='Ein Absatz'><cms:if k_error>SEED-ERROR <cms:show k_error /></cms:if><cms:set tile_id=k_last_insert_id 'global' /></cms:db_persist>
            <cms:capture into='tiles' is_json='1'>[{"pid":"<cms:show tile_id />"}]</cms:capture>
            <cms:capture into='rows' is_json='1'>[{"titel":"Erste"},{"titel":"Zweite"}]</cms:capture>
            <cms:db_persist _masterpage='olddata.php' _mode='create' _invalidate_cache='0' k_page_title='Alt' k_page_name='alt' k_publish_date='2026-01-01 08:00:00' zeilen=rows inhalt=tiles><cms:if k_error>SEED-ERROR <cms:show k_error /></cms:if></cms:db_persist>done
            TPL);
        self::assertSame('done', self::clean($site->get('eq.php?c=olddata/seed&tile=' . rawurlencode($tile), true)));

        // ... and then it gets a second one
        $site->write('olddata.php', sprintf(self::TEMPLATE, "\n        <cms:editable name='neu' type='text' />"));
        $site->visitAsAdmin('olddata.php');

        self::$id = $site->value("SELECT p.id FROM couch_pages p JOIN couch_templates t ON t.id = p.template_id WHERE t.name = 'olddata.php' AND p.page_name = 'alt'");
        $database = new PDO('sqlite:' . $site->dir . '/storage/database/couch.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $database->prepare('UPDATE couch_pages SET menu_text = NULL WHERE id = ?')->execute([self::$id]);
        $database->exec("UPDATE couch_templates SET custom_params = NULL WHERE name = 'olddata.php'");
        $site->phpErrors();
    }

    public function testTheFrontEndShowsThem(): void
    {
        self::$site->newVisitor();
        $page = self::clean(self::$site->get('olddata.php?p=' . self::$id));

        self::assertStringContainsString('ROWS=[Erste/;Zweite/;]', $page);
        self::assertStringContainsString('TILES=[LISTE Ein Absatz]', $page);
        // (the menu title falls back to the title when the menu text is empty; the default page comes first)
        self::assertMatchesRegularExpression('~MENU=\[[^\]]*;Alt;\]~', $page);
    }

    public function testTheAdminPanelShowsAndSavesThem(): void
    {
        $site = self::$site;
        $list = $site->get('couch/?o=olddata.php&q=list', true);
        self::assertSame(1, preg_match('~href="([^"]*q=edit/[0-9a-f]+/' . self::$id . ')"~', $list->body, $m), self::clean($list));
        $edit = html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5);

        $form = $site->get($edit, true);
        self::assertSame(200, $form->status);
        self::assertStringContainsString('LISTE Ein Absatz', $form->body, 'The tile is listed with its own list view');

        // sent back unchanged, as a browser sends it (the box "points to another page" is not ticked)
        $fields = self::fields($form->body);
        self::assertArrayHasKey('k_hid_k_admin_frm', $fields);
        self::assertArrayNotHasKey('f_k_is_pointer', $fields);
        $saved = $site->post($edit, $fields, true);
        self::assertSame(200, $saved->status);
        self::assertStringNotContainsString('alert-error', $saved->body);

        $site->newVisitor();
        self::assertStringContainsString('ROWS=[Erste/;Zweite/;]', self::clean($site->get('olddata.php?p=' . self::$id)));
    }

    public function testTheHtaccessGeneratorReadsThem(): void
    {
        $rules = self::$site->get('couch/gen_htaccess.php', true);

        self::assertSame(200, $rules->status);
        self::assertStringContainsString('olddata.php', $rules->body);
    }

    /**
     * The fields of the edit form as a browser posts them: boxes that are not ticked are left out.
     *
     * @return array<string, string>
     */
    private static function fields(string $html): array
    {
        $document = new \DOMDocument();
        $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($document);
        $fields = [];
        foreach ($xpath->query('//form[@id="k_admin_frm"]//*[self::input or self::textarea or self::select][@name]') ?: [] as $element) {
            if (!$element instanceof \DOMElement) {
                continue;
            }
            $name = $element->getAttribute('name');
            $type = strtolower($element->getAttribute('type'));
            if ($element->tagName === 'textarea') {
                $fields[$name] = $element->textContent;
            } elseif ($element->tagName === 'select') {
                $first = static fn(string $query): ?object => ($found = $xpath->query($query, $element)) !== false ? $found->item(0) : null;
                $option = $first('.//option[@selected]') ?? $first('.//option');
                if ($option instanceof \DOMElement) {
                    $fields[$name] = $option->getAttribute('value');
                }
            } elseif (in_array($type, ['checkbox', 'radio'], true)) {
                if ($element->hasAttribute('checked')) {
                    $fields[$name] = $element->getAttribute('value');
                }
            } elseif (!in_array($type, ['file', 'submit', 'button', 'image', 'reset'], true)) {
                $fields[$name] = $element->getAttribute('value');
            }
        }

        return $fields;
    }
}
