<?php

declare(strict_types=1);

namespace CouchCMS\Tests\Twig;

use CouchCMS\Tests\Support\Corpus;
use CouchCMS\Tests\Support\TwigTestCase;

/**
 * Tags that define a template and look at the tags inside them, or rewrite those: a row of the grid puts
 * its group on the editables inside it, a mosaic collects its tiles, the globals number their fields, and
 * the function of a conditional field is stored with the field and translated to JavaScript by the admin
 * panel. tests/Twig/corpus/site/addons-legacy.php and tests/Twig/corpus/pages/addons.twig say the same.
 */
final class DefinitionsTest extends TwigTestCase
{
    private const array PAGES = ['legacy' => 'addons-legacy.php', 'twig' => 'addons-twig.php'];

    /** @var list<string> the templates of the tiles: absatz and zitat of the legacy page, then of the Twig page */
    private static array $tiles = [];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        Corpus::install(self::$site);

        foreach (self::PAGES as $page) {
            self::$site->visitAsAdmin($page);
            self::$site->visitAsAdmin($page); // (the globals read what the first visit created)
        }

        // The tiles of a mosaic are pages of templates of their own, in the order of the visits above.
        $statement = self::$site->pdo()->prepare("SELECT name FROM couch_templates WHERE type = 'tile' AND (name LIKE ? ESCAPE '!' OR name LIKE ? ESCAPE '!') ORDER BY id");
        $statement->execute(['%!_absatz', '%!_zitat']);
        $tiles = array_column($statement->fetchAll(), 'name');
        self::assertCount(4, $tiles, 'Each of the two pages defines two tiles');
        self::$tiles = $tiles;
        foreach (array_values(self::PAGES) as $i => $page) {
            $seeded = self::$site->get('addons-seed.php?tpl=' . $page . '&absatz=' . $tiles[2 * $i] . '&zitat=' . $tiles[2 * $i + 1], true);
            self::assertStringNotContainsString('SEED-ERROR', $seeded->body);
            self::assertStringContainsString('SEEDED', $seeded->body);
        }
        self::$site->phpErrors();
    }

    public function testBothNotationsDefineTheSameFields(): void
    {
        $fields = static function (string $template): array {
            $statement = self::$site->pdo()->prepare('SELECT f.* FROM couch_fields f JOIN couch_templates t ON t.id = f.template_id WHERE t.name = ? ORDER BY f.k_order, f.name');
            $statement->execute([$template]);
            $rows = $statement->fetchAll();
            foreach ($rows as &$row) {
                unset($row['id'], $row['template_id']);
                // what is stored of a function are parser nodes, and those differ: both have one, or none
                $row['not_active'] = (string) $row['not_active'] !== '' ? 'function' : '';
                if ($row['k_type'] === '__mosaic') {
                    // (both name the templates of the tiles, which are created with random names)
                    $row['custom_params'] = strlen((string) $row['custom_params']);
                    $row['_html'] = preg_replace("~schema='[^']*'~", "schema='…'", (string) $row['_html']);
                }
                if ($row['k_type'] === 'row') {
                    $row['default_data'] = trim((string) $row['default_data']);
                }
            }

            return $rows;
        };

        $legacy = $fields(self::PAGES['legacy']);
        self::assertSame(['datei', 'inhalt', 'kind', 'links', 'rechts', 'text_note', 'video_url', 'zeile'], array_column($legacy, 'name'));
        self::assertSame(['links' => 'zeile', 'rechts' => 'zeile'], array_filter(array_column($legacy, 'k_group', 'name')), 'The row takes the editables inside it');
        self::assertSame(['text_note' => 'function', 'video_url' => 'function'], array_filter(array_column($legacy, 'not_active', 'name')));
        self::assertSame($legacy, $fields(self::PAGES['twig']));

        $globals = $fields(self::PAGES['legacy'] . '__globals');
        self::assertSame(['site_claim', 'site_footer'], array_column($globals, 'name'));
        self::assertSame($globals, $fields(self::PAGES['twig'] . '__globals'));
    }

    /**
     * A tile takes the fields of a snippet it embeds, as the globals do (site_footer above): {{ embed() }}
     * has to reach the tile as the child that <cms:embed> is, or the tile defines nothing and the next visit
     * of a super-admin marks the fields that were there as deleted.
     */
    public function testATileTakesTheFieldsOfAnEmbeddedSnippet(): void
    {
        $fields = static function (string $template): array {
            $statement = self::$site->pdo()->prepare('SELECT f.name, f.label, f.k_type, f.deleted FROM couch_fields f JOIN couch_templates t ON t.id = f.template_id WHERE t.name = ? ORDER BY f.name');
            $statement->execute([$template]);

            return $statement->fetchAll();
        };
        [, $legacyZitat, , $twigZitat] = self::$tiles;

        $legacy = $fields($legacyZitat);
        self::assertSame(['zitat_autor', 'zitat_text'], array_column($legacy, 'name'));
        self::assertSame([0, 0], array_map('intval', array_column($legacy, 'deleted')));
        self::assertSame($legacy, $fields($twigZitat));

        // and a further visit of a super-admin keeps them
        self::$site->visitAsAdmin(self::PAGES['twig']);
        self::assertSame($legacy, $fields($twigZitat));
    }

    public function testThePagesShowTheSameContent(): void
    {
        foreach (['kacheln', 'text'] as $name) {
            $html = [];
            foreach (self::PAGES as $notation => $page) {
                $id = self::$site->value('SELECT p.id FROM couch_pages p JOIN couch_templates t ON t.id = p.template_id WHERE t.name = ? AND p.page_name = ?', [$page, $name]);
                $html[$notation] = self::clean(self::$site->get($page . '?p=' . $id));
            }
            self::assertSame($html['legacy'], $html['twig']);
            self::assertStringContainsString('GLOBAL=[Der Claim|Der Claim]', $html['twig']);
        }

        self::assertStringContainsString('PAGE kacheln kind=video video=http://example.org/v;', $html['twig'] = self::page('twig', 'kacheln'));
        self::assertStringContainsString('MOSAIC=[absatz:Erster Absatz &amp; mehr;zitat:Ein Zitat (Jemand);]', $html['twig']);
        // the field that is not active for this kind of page was not stored
        self::assertStringContainsString('PAGE text kind=text video=;', self::page('twig', 'text'));
    }

    public function testTheAdminPanelGetsTheSameScriptForConditionalFields(): void
    {
        $script = [];
        foreach (self::PAGES as $notation => $page) {
            $list = self::$site->get('couch/?o=' . $page . '&q=list', true);
            self::assertSame(1, preg_match('~href="([^"]*o=' . preg_quote($page, '~') . '&(?:amp;)?q=edit/[^"]*)"~', $list->body, $m), 'No edit link in the list of ' . $page);
            $form = self::$site->get(substr(html_entity_decode($m[1] ?? ''), strlen(self::$site->url)), true);
            self::assertSame(200, $form->status, self::clean($form));

            self::assertSame(1, preg_match('~var dependencies = \{.*?setup\(\$form, dependencies\);~s', $form->body, $js), 'No script for conditional fields in the form of ' . $page);
            $script[$notation] = (string) preg_replace('/\s+/', ' ', $js[0] ?? '');
        }

        self::assertStringContainsString("if(kind == 'video'){ return 0; //show } else{ return 1; //hide }", $script['legacy']);
        self::assertStringContainsString("return ( kind=='video' ) ? 1 : 0;", $script['legacy']);
        self::assertSame($script['legacy'], $script['twig']);
    }

    public function testRoutesDefinedInTwigMatchAndLinkLikeTheirLegacyTwins(): void
    {
        foreach (['routes-legacy.php', 'routes-twig.php'] as $page) {
            self::$site->visitAsAdmin($page);
            // (routes are kept from the second visit on: the first one creates the template)
            self::assertStringStartsWith('ROUTE=[list]', self::clean(self::$site->visitAsAdmin($page)));
        }

        $seen = [];
        foreach (['', 'item/5', 'item/x', 'by-name/abc', 'by-name/abc/lang', 'by-name/a', 'nothing/here'] as $path) {
            $legacy = self::clean(self::$site->get('routes-legacy.php?q=' . $path));
            $twig = self::clean(self::$site->get('routes-twig.php?q=' . $path));
            self::assertSame($legacy, str_replace('routes-twig.php', 'routes-legacy.php', $twig), 'path "' . $path . '"');
            $seen[$path] = substr($twig, 0, (int) strpos($twig, ' LINKS='));
        }

        self::assertSame([
            '' => 'ROUTE=[list] ID=[] SLUG=[/]',
            'item/5' => 'ROUTE=[item] ID=[5] SLUG=[/]',
            'item/x' => 'ROUTE=[] ID=[] SLUG=[/]',                      // the constraint refuses it
            'by-name/abc' => 'ROUTE=[] ID=[] SLUG=[/]',                 // (a default value does not make a segment optional)
            'by-name/abc/lang' => 'ROUTE=[named] ID=[] SLUG=[abc/lang]',
            'by-name/a' => 'ROUTE=[] ID=[] SLUG=[/]',                   // the validator refuses it
            'nothing/here' => 'ROUTE=[] ID=[] SLUG=[/]',
        ], $seen);
    }

    private static function page(string $notation, string $name): string
    {
        $id = self::$site->value('SELECT p.id FROM couch_pages p JOIN couch_templates t ON t.id = p.template_id WHERE t.name = ? AND p.page_name = ?', [self::PAGES[$notation], $name]);

        return self::clean(self::$site->get(self::PAGES[$notation] . '?p=' . $id));
    }
}
