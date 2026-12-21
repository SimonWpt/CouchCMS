<?php

declare(strict_types=1);

namespace CouchCMS\Tests\Twig;

use CouchCMS\Tests\Support\Corpus;
use CouchCMS\Tests\Support\TwigTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * `bin/couch template:convert` on a whole small site (tests/Twig/convert-site), built the way real Couch
 * sites are: page files that do little but embed snippets, the fields defined in a snippet, a function
 * that is defined in one snippet and called from the page, a variable that one snippet sets for another,
 * and a variable with a hyphen in its name. Every page has to look the same afterwards.
 */
final class ConvertSiteTest extends TwigTestCase
{
    private const string DIR = __DIR__ . '/convert-site';

    /** @var array<string, string> name => path of the request */
    private static array $urls = [];

    /** @var array<string, string> */
    private static array $before = [];

    /** @var array{code: int, out: string, err: string} */
    private static array $dry;

    /** @var array<string, string> what the dry run left on disk */
    private static array $afterDry = [];

    /** @var array{code: int, out: string, err: string} */
    private static array $run;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        $site = self::$site;

        foreach (self::fixture() as $target => $content) {
            $site->write($target, $content);
        }
        foreach (['cs-shop.php', 'cs-shop.php', 'cs-info.php'] as $page) {
            $site->visitAsAdmin($page);
        }
        $seeded = $site->get('cs-seed.php', true);
        self::assertStringNotContainsString('SEED-ERROR', $seeded->body);
        self::assertStringContainsString('SEEDED=4', $seeded->body, implode(' | ', $site->phpErrors()));

        $id = static fn(string $table, string $column, string $name): string => $site->value(
            "SELECT x.id FROM $table x JOIN couch_templates t ON t.id = x.template_id WHERE t.name = 'cs-shop.php' AND x.$column = ?",
            [$name],
        );
        self::$urls = [
            'list' => 'cs-shop.php',
            'folder' => 'cs-shop.php?f=' . $id('couch_folders', 'name', 'neu'),
            'page with photos' => 'cs-shop.php?p=' . $id('couch_pages', 'page_name', 'apfel'),
            'page with html' => 'cs-shop.php?p=' . $id('couch_pages', 'page_name', 'birne'),
            'info' => 'cs-info.php',
        ];
        foreach (self::$urls as $name => $url) {
            $site->newVisitor();
            self::$before[$name] = self::clean($site->get($url));
        }

        self::$dry = $site->cli(['template:convert', 'cs-shop.php', 'cs-info.php', 'cs']);
        self::$afterDry = [
            'page' => (string) file_get_contents($site->dir . '/cs-shop.php'),
            'twig' => is_file($site->dir . '/couch/snippets/cs/fe/list.twig') ? 'written' : 'none',
            'backup' => is_dir($site->dir . '/storage/template-backup') ? 'written' : 'none',
        ];

        self::$run = $site->cli(['template:convert', 'cs-shop.php', 'cs-info.php', 'cs', '--write']);
        // as after every change of a template: the super-admin opens it once
        foreach (['cs-shop.php', 'cs-shop.php', 'cs-info.php'] as $page) {
            $site->visitAsAdmin($page);
        }
        $site->phpErrors();
    }

    public function testWithoutWriteNothingChanges(): void
    {
        self::assertSame(0, self::$dry['code'], self::$dry['out'] . self::$dry['err']);
        self::assertStringContainsString('Nothing was written (--write does).', self::$dry['out']);
        self::assertStringContainsString('cs-shop.php -> couch/snippets/pages/cs-shop.twig [converted]', self::$dry['out']);
        self::assertSame(self::fixture()['cs-shop.php'], self::$afterDry['page']);
        self::assertSame('none', self::$afterDry['twig']);
        self::assertSame('none', self::$afterDry['backup']);
    }

    public function testTheReportSaysWhatWasDoneAndWhatToLookAt(): void
    {
        $out = self::$run['out'];
        self::assertSame(0, self::$run['code'], $out . self::$run['err']);

        self::assertStringContainsString('couch/snippets/cs/fe/list.html -> couch/snippets/cs/fe/list.twig [written]', $out);
        self::assertStringContainsString('cs-shop.php -> couch/snippets/pages/cs-shop.twig [written]', $out);
        self::assertMatchesRegularExpression('~The original is in storage/template-backup/\d{8}-\d{6}/cs-shop\.php\.~', $out);
        self::assertStringNotContainsString('[failed]', $out);
        self::assertStringNotContainsString('kept:', $out);

        // a variable with a hyphen, named in converted files only
        self::assertStringContainsString('renamed: line 2: "list-title" is called "list_title" now', $out);
        // a snippet outside of what was converted
        self::assertStringContainsString('embed: line 14: "cs-old/note.html" has no Twig version', $out);
        // PHP code of the site's own in front of the template stays in the page file
        self::assertStringContainsString('info: line 3: The PHP code in front of the template stays in the page file', $out);
        self::assertStringContainsString("The scope 'global' was removed from 1 <cms:set>", $out);
        self::assertMatchesRegularExpression('~raw: line \d+: "k_page_title" got \|raw~', $out);
        self::assertStringNotContainsString('"cs_text" got |raw', $out, 'A richtext field is HTML by itself');
        self::assertStringNotContainsString('"k_page_link" got |raw', $out);

        // plain text, no HTML: white space may count
        self::assertMatchesRegularExpression('~Convert them with --exact:\n    couch/snippets/cs/toolbar\.inc\n~', $out);

        // the legacy snippets are still there, and nothing names them any more
        self::assertStringContainsString("No file names these legacy snippets any more (deleting them is up to you):\n", $out);
        $leftOver = substr($out, (int) strpos($out, 'No file names these legacy snippets any more'));
        foreach (['be/shop.html', 'fe/detail.html', 'fe/footer.html', 'fe/head.html', 'fe/list.html', 'func/header.html', 'toolbar.inc'] as $snippet) {
            self::assertStringContainsString("    couch/snippets/cs/" . $snippet . "\n", $leftOver);
        }
        self::assertStringNotContainsString("    couch/snippets/cs-old/note.html\n", $leftOver);
        self::assertMatchesRegularExpression('~^9 file\(s\): 9 written\.$~m', $out);
    }

    public function testFilesAreWhereTheyBelong(): void
    {
        $dir = self::$site->dir;
        $fixture = self::fixture();

        self::assertSame("<?php require_once( 'couch/cms.php' ); COUCH::render( 'pages/cs-shop.twig' );\n", file_get_contents($dir . '/cs-shop.php'));
        self::assertSame(
            "<?php require_once( 'couch/cms.php' );\nheader( 'X-Cs-Info: 1' ); // a page file with code of its own in front of the template\nCOUCH::render( 'pages/cs-info.twig' );\n",
            file_get_contents($dir . '/cs-info.php'),
        );
        $backups = glob($dir . '/storage/template-backup/*/cs-shop.php') ?: [];
        self::assertCount(1, $backups);
        self::assertSame($fixture['cs-shop.php'], file_get_contents($backups[0]));

        // a snippet stays as it is, next to its Twig version
        foreach (['cs/fe/list.html', 'cs/be/shop.html', 'cs/toolbar.inc'] as $snippet) {
            self::assertSame($fixture['couch/snippets/' . $snippet], file_get_contents($dir . '/couch/snippets/' . $snippet));
        }

        $page = (string) file_get_contents($dir . '/couch/snippets/pages/cs-shop.twig');
        self::assertStringContainsString("{{ template(title='Laden', order=50, clonable=1) }}", $page);
        self::assertStringContainsString("{{ embed('cs/fe/head.twig') }}", $page);
        self::assertStringContainsString("{{ call(value='header', title='Der Laden') }}", $page);
        self::assertStringContainsString('{% if k_is_list or k_is_folder %}', $page);

        $list = (string) file_get_contents($dir . '/couch/snippets/cs/fe/list.twig');
        self::assertStringContainsString("{% set list_title = 'Neues' %}", $list);
        self::assertStringContainsString('<h2>{{ list_title|raw }}</h2>', $list);
        self::assertStringContainsString("{% pages masterpage='cs-shop.php', orderby='page_name', order='asc', folder=foldername, limit=6, paginate=1 %}", $list);
        self::assertStringContainsString('{% set shown = k_count %}', $list);
        self::assertStringContainsString('<a href="{{ k_page_link }}" class="item {% if k_count == \'1\' %}first{% endif %}">', $list);
        self::assertStringContainsString("{% excerptHTML count=4 %}{{ cs_text }}{% endexcerptHTML %}", $list);

        self::assertStringContainsString("custom_toolbar=embed('cs/toolbar.twig')", (string) file_get_contents($dir . '/couch/snippets/cs/be/shop.twig'));
        self::assertStringContainsString("{{ embed('cs-old/note.html', text='Hallo & willkommen') -}}", (string) file_get_contents($dir . '/couch/snippets/pages/cs-info.twig'));
    }

    /** @return iterable<string, array{string}> */
    public static function pages(): iterable
    {
        foreach (['list', 'folder', 'page with photos', 'page with html', 'info'] as $name) {
            yield $name => [$name];
        }
    }

    #[DataProvider('pages')]
    public function testEveryPageLooksTheSame(string $name): void
    {
        self::$site->newVisitor();
        $after = self::$site->get(self::$urls[$name]);

        self::assertSame(200, $after->status, self::clean($after));
        self::assertNotSame('', self::$before[$name]);
        self::assertStringContainsString('</html>', self::$before[$name]);
        self::assertSame(Corpus::html(self::$before[$name]), Corpus::html(self::clean($after)));
    }

    public function testTheAdminPanelStillListsThePages(): void
    {
        $list = self::$site->get('couch/?o=cs-shop.php&q=list', true);

        self::assertSame(200, $list->status);
        self::assertStringContainsString('Apfel', $list->body);
        self::assertStringContainsString('Clementine', $list->body);
        self::assertStringNotContainsString('has changed: open the template', $list->body);
    }

    public function testASecondRunLeavesWhatIsThere(): void
    {
        $list = self::$site->dir . '/couch/snippets/cs/fe/footer.twig';
        file_put_contents($list, "{# edited by hand #}\n" . file_get_contents($list));

        $again = self::$site->cli(['template:convert', 'cs-shop.php', 'cs/fe', '--write']);

        self::assertSame(0, $again['code'], $again['out'] . $again['err']);
        self::assertStringContainsString("cs-shop.php [skipped]\n    This page file renders a Twig file already.", $again['out']);
        self::assertStringContainsString("couch/snippets/cs/fe/footer.html -> couch/snippets/cs/fe/footer.twig [exists]\n    The Twig file exists and was not touched (--force overwrites it).", $again['out']);
        self::assertStringStartsWith('{# edited by hand #}', (string) file_get_contents($list));

        $forced = self::$site->cli(['template:convert', 'cs/fe/footer.html', '--write', '--force']);
        self::assertSame(0, $forced['code'], $forced['out'] . $forced['err']);
        self::assertStringContainsString('couch/snippets/cs/fe/footer.html -> couch/snippets/cs/fe/footer.twig [written]', $forced['out']);
        self::assertStringStartsWith('<footer>', (string) file_get_contents($list));
    }

    public function testASingleFileIsShown(): void
    {
        $shown = self::$site->cli(['template:convert', 'cs-old/note.html']);
        self::assertSame(0, $shown['code'], $shown['out'] . $shown['err']);
        self::assertStringStartsWith("<p class=\"note\">{{ text|raw }}</p>\n", $shown['out']);
        self::assertStringContainsString('raw: line 1: "text" got |raw', $shown['out']);
        self::assertFileDoesNotExist(self::$site->dir . '/couch/snippets/cs-old/note.twig');

        $escaped = self::$site->cli(['template:convert', self::$site->dir . '/couch/snippets/cs-old/note.html', '--no-raw']);
        self::assertStringStartsWith("<p class=\"note\">{{ text }}</p>\n", $escaped['out']);
        self::assertStringContainsString('raw: line 1: "text" is escaped now', $escaped['out']);
    }

    public function testWhatCannotBeConvertedIsLeftAloneAndNamed(): void
    {
        $site = self::$site;
        $site->write('couch/snippets/cs-bad/broken.html', "ok\n<cms:if a>never closed");
        $site->write('couch/snippets/cs-bad/fine.html', '<cms:show k_page_id />');

        $result = $site->cli(['template:convert', 'cs-code.php', 'cs-bad', 'cs/fe/list.twig', 'no-such-file.html', '--write']);
        $out = $result['out'];

        self::assertSame(1, $result['code'], $out . $result['err']);
        self::assertMatchesRegularExpression('~^cs-code\.php -> couch/snippets/pages/cs-code\.twig \[failed\]\n    The file holds PHP code inside or behind its template~m', $out);
        self::assertSame(self::fixture()['cs-code.php'], file_get_contents($site->dir . '/cs-code.php'));
        self::assertFileDoesNotExist($site->dir . '/couch/snippets/pages/cs-code.twig');
        self::assertMatchesRegularExpression('~^couch/snippets/cs-bad/broken\.html -> couch/snippets/cs-bad/broken\.twig \[failed\]\n    The legacy parser refuses the file: .* \(line 2\)\.~m', $out);
        self::assertStringContainsString('couch/snippets/cs-bad/fine.html -> couch/snippets/cs-bad/fine.twig [written]', $out);
        self::assertStringContainsString("couch/snippets/cs/fe/list.twig [failed]\n    This is a Twig file already.", $out);
        self::assertStringContainsString("no-such-file.html [failed]\n    No such file or folder.", $out);
        self::assertSame('{{ k_page_id }}', file_get_contents($site->dir . '/couch/snippets/cs-bad/fine.twig'));
    }

    /** @return array<string, string> path in the site => content */
    private static function fixture(): array
    {
        $files = [];
        foreach (['pages' => '', 'snippets' => 'couch/snippets/'] as $part => $target) {
            $root = self::DIR . '/' . $part;
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file instanceof \SplFileInfo && $file->isFile()) {
                    $files[$target . substr($file->getPathname(), strlen($root) + 1)] = (string) file_get_contents($file->getPathname());
                }
            }
        }

        return $files;
    }
}
