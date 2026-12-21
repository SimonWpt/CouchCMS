<?php

declare(strict_types=1);

namespace CouchCMS\Tests\Twig;

use CouchCMS\Tests\Support\TwigTestCase;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Lists leave out what the access level of the visitor does not allow. show_restricted='1' is the choice of
 * the template author to list it all the same: some sites keep data in protected pages (the external
 * target of a menu item, say). Opening such a page stays protected.
 */
final class RestrictedPagesTest extends TwigTestCase
{
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        $page = static fn(string $title, string $fields): string => "<?php require_once( 'couch/cms.php' ); ?><cms:template title='$title' clonable='1' commentable='1'>$fields</cms:template><cms:if k_is_page>PAGE <cms:show ziel /></cms:if><?php COUCH::invoke(); ?>";
        self::$site->write('stufe.php', $page('Stufe', "<cms:editable name='ziel' type='text' /><cms:editable name='rel' type='relation' masterpage='stufe.php' />"));
        self::$site->write('tresor.php', $page('Tresor', "<cms:editable name='ziel' type='text' />"));
        self::$site->write('baum.php', str_replace("clonable='1'", "clonable='1' nested_pages='1'", $page('Baum', "<cms:editable name='ziel' type='text' />")));
        self::$site->visitAsAdmin('stufe.php');
        self::$site->visitAsAdmin('baum.php');
        self::$site->visitAsAdmin('tresor.php');

        $create = static fn(string $template, string $name, string $day, string $more = ''): string => "<cms:db_persist _masterpage='$template' _mode='create' _invalidate_cache='0' k_page_title='$name' k_page_name='$name' k_publish_date='2026-05-$day 10:00:00' ziel='https://$name.example' $more>"
            . "<cms:if k_error>SEED-ERROR <cms:show k_error /></cms:if><cms:set last_id=k_last_insert_id 'global' /></cms:db_persist>";
        self::$site->write('couch/snippets/stufe/seed.html', $create('stufe.php', 'gesperrt', '02') . $create('stufe.php', 'offen', '01', 'rel=last_id') . $create('tresor.php', 'innen', '03')
            . $create('baum.php', 'oben', '01') . $create('baum.php', 'zu', '02') . $create('baum.php', 'kind', '03', 'k_nested_parent_id=last_id') . 'done');
        self::assertSame('done', self::clean(self::$site->get('eq.php?c=stufe/seed', true)));

        $database = new PDO('sqlite:' . self::$site->dir . '/storage/database/couch.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $database->exec("UPDATE couch_pages SET access_level = 7 WHERE page_name IN ('gesperrt', 'zu', 'kind')");
        // the default pages are dated "now" and would turn up in the lists a second later
        $database->exec("UPDATE couch_pages SET publish_date = '0000-00-00 00:00:00' WHERE page_name LIKE 'default-page-%' AND template_id IN (SELECT id FROM couch_templates WHERE name IN ('stufe.php', 'tresor.php', 'baum.php'))");
        $database->exec("UPDATE couch_templates SET access_level = 7 WHERE name = 'tresor.php'");
        foreach (['offen', 'gesperrt'] as $name) {
            $database->prepare(
                "INSERT INTO couch_comments (tpl_id, page_id, name, email, link, ip_addr, date, data, approved) SELECT template_id, id, ?, 'a@example.org', '', '', '2026-05-04 10:00:00', 'x', 1 FROM couch_pages WHERE page_name = ?",
            )->execute(['K-' . $name, $name]);
        }
    }

    /** @return iterable<string, array{string, string, string}> tag with %s for the parameter, output without and with it */
    public static function lists(): iterable
    {
        yield 'pages' => ["<cms:pages masterpage='stufe.php' orderby='page_name' order='asc' %s><cms:show k_page_name />=<cms:show ziel />;</cms:pages>", 'offen=https://offen.example;', 'gesperrt=https://gesperrt.example;offen=https://offen.example;'];
        yield 'one page by its name' => ["[<cms:pages masterpage='stufe.php' page_name='gesperrt' limit='1' %s><cms:get 'ziel' /></cms:pages>]", '[]', '[https://gesperrt.example]'];
        yield 'the number of pages' => ["<cms:pages masterpage='stufe.php' count_only='1' %s />", '1', '2'];
        yield 'a protected template' => ["[<cms:pages masterpage='tresor.php' %s><cms:show ziel /></cms:pages>]", '[]', '[https://innen.example]'];
        yield 'related pages' => ["[<cms:pages masterpage='stufe.php' page_name='offen'><cms:related_pages 'rel' %s><cms:show k_page_name /></cms:related_pages></cms:pages>]", '[]', '[gesperrt]'];
        yield 'calendar' => ["<cms:calendar date='2026-05-01' masterpage='stufe.php' %s><cms:weeks><cms:days><cms:entries><cms:show k_page_name />;</cms:entries></cms:days></cms:weeks></cms:calendar>", 'offen;', 'offen;gesperrt;'];
        yield 'comments' => ["<cms:comments masterpage='stufe.php' order='asc' %s><cms:show k_comment_author />;</cms:comments>", 'K-offen;', 'K-offen;K-gesperrt;'];
        yield 'nested pages' => ["<cms:nested_pages masterpage='baum.php' orderby='name' include_custom_fields='1' %s><cms:show k_level />.<cms:show k_nestedpage_name />=<cms:show ziel />;</cms:nested_pages>", '0.oben=https://oben.example;', '0.oben=https://oben.example;0.zu=https://zu.example;1.kind=https://kind.example;'];
        yield 'both lists on one page' => ["<cms:nested_pages masterpage='baum.php' show_restricted='1'></cms:nested_pages><cms:nested_pages masterpage='baum.php' orderby='name' %s><cms:show k_nestedpage_name />;</cms:nested_pages>", 'oben;', 'oben;zu;kind;'];
        yield 'parents of a nested page' => ["[<cms:parent_nested_pages masterpage='baum.php' page_name='kind' %s><cms:show k_nestedpage_name /></cms:parent_nested_pages>]", '[]', '[zu]'];
    }

    #[DataProvider('lists')]
    public function testProtectedPagesAreListedOnlyOnRequest(string $tag, string $default, string $all): void
    {
        self::$site->newVisitor();
        foreach (['' => $default, "show_restricted='0'" => $default, "show_restricted='1'" => $all] as $parameter => $expected) {
            $name = 'stufe/list-' . md5($tag . $parameter); // (a snippet that changes within a second may come from the cache)
            $this->pair($name, sprintf($tag, $parameter), null);
            self::assertSame($expected, $this->legacy($name), $parameter);
        }
        // whoever has the access level needs no parameter
        self::assertSame($all, $this->legacy('stufe/list-' . md5($tag), '', true));
    }

    public function testAMenuShowsProtectedPagesOnRequest(): void
    {
        self::$site->newVisitor();
        foreach (['' => 1, "show_restricted='1'" => 3] as $parameter => $items) {
            $name = 'stufe/menu-' . $items;
            $this->pair($name, "<cms:menu masterpage='baum.php' $parameter />", null);
            self::assertSame($items, substr_count($this->legacy($name), '<li '), $parameter);
        }
    }

    public function testTheSameInTwig(): void
    {
        self::$site->newVisitor();
        $this->pair('stufe/twig', null, "{% pages masterpage='stufe.php', page_name='gesperrt', show_restricted=1 %}{{ ziel }}{% endpages %}");

        self::assertSame('https://gesperrt.example', $this->twig('stufe/twig'));
    }

    public function testOpeningAProtectedPageStillNeedsTheAccessLevel(): void
    {
        self::$site->newVisitor();
        $id = self::$site->value("SELECT id FROM couch_pages WHERE page_name = 'gesperrt'");

        self::assertStringNotContainsString('gesperrt.example', self::$site->getWithoutRedirect('stufe.php?p=' . $id)->body);
        self::assertStringContainsString('PAGE https://gesperrt.example', self::$site->get('stufe.php?p=' . $id, true)->body);
    }
}
