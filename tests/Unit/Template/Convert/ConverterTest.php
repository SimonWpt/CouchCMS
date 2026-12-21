<?php

declare(strict_types=1);

namespace CouchCMS\Tests\Unit\Template\Convert;

use CouchCMS\Template\Twig\Convert\Converter;
use CouchCMS\Template\Twig\Convert\Dialect;
use CouchCMS\Template\Twig\Convert\PageFile;
use PHPUnit\Framework\TestCase;

/** What the converter decides by looking at more than one file, and how it treats page files. */
final class ConverterTest extends TestCase
{
    private string $dir;

    public static function setUpBeforeClass(): void
    {
        if (!defined('K_COUCH_DIR')) {
            define('K_COUCH_DIR', dirname(__DIR__, 4) . '/couch/');
        }
        require_once K_COUCH_DIR . 'parser/parser.php';
    }

    protected function setUp(): void
    {
        $GLOBALS['FUNCS'] = new class {
            /** @param array<int, mixed> $args */
            public function dispatch_event(string $event, array $args = []): bool
            {
                return false;
            }
        };
        $this->dir = sys_get_temp_dir() . '/couch-converter-' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/couch/snippets', 0o750, true);
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            if ($file instanceof \SplFileInfo) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
        }
        rmdir($this->dir);
    }

    public function testAVariableWithAHyphenIsRenamedOnlyWhenEveryPlaceThatNamesItIsConverted(): void
    {
        $this->put('couch/snippets/a/set.html', "<cms:set all-mine='1' /><cms:set also-elsewhere='1' /><cms:set as-text='1' /><cms:set new-taken='1' />");
        $this->put('couch/snippets/a/read.html', "<cms:if all-mine == '1'><cms:show all-mine /></cms:if><cms:show also-elsewhere /><cms:show as-text /><cms:get 'as-text' /><cms:show new-taken /><cms:show new_taken />");
        $this->put('couch/snippets/b/other.html', '<cms:show also-elsewhere />');

        $report = $this->converter()->run([$this->dir . '/couch/snippets/a'], true);

        self::assertSame(['written', 'written'], array_column($report['files'], 'status'));
        self::assertSame("{% set all_mine = '1' %}{% do set_var('also-elsewhere', '1') %}{% do set_var('as-text', '1') %}{% do set_var('new-taken', '1') %}", $this->get('couch/snippets/a/set.twig'));
        self::assertSame(
            "{% if all_mine == '1' %}{{ all_mine|raw }}{% endif %}{{ var('also-elsewhere')|raw }}{{ var('as-text')|raw }}{{ get('as-text') }}{{ var('new-taken')|raw }}{{ new_taken|raw }}",
            $this->get('couch/snippets/a/read.twig'),
        );
    }

    public function testAnEmbedNamesTheTwigVersionWhereThereIsOne(): void
    {
        $this->put('couch/snippets/inc/new.html', 'new');
        $this->put('couch/snippets/inc/earlier.html', 'earlier');
        $this->put('couch/snippets/inc/earlier.twig', 'earlier');
        $this->put('couch/snippets/other/legacy.html', 'legacy');
        $this->put('couch/snippets/inc/main.html', "<cms:embed 'inc/new.html' /><cms:embed '/inc/earlier.html' /><cms:embed 'other/legacy.html' />");

        $report = $this->converter()->run([$this->dir . '/couch/snippets/inc'], true);

        self::assertSame("{{ embed('inc/new.twig') }}{{ embed('inc/earlier.twig') }}{{ embed('other/legacy.html') }}", $this->get('couch/snippets/inc/main.twig'));
        self::assertSame('earlier', $this->get('couch/snippets/inc/earlier.twig'), 'A Twig file that exists is not overwritten');
        self::assertSame(['exists', 'written', 'written'], array_column($report['files'], 'status'));

        // a dry run says so beforehand, and --force overwrites
        $dry = $this->converter()->run([$this->dir . '/couch/snippets/inc/earlier.html']);
        self::assertSame(['converted', 'The Twig file exists: --write leaves it as it is (--force overwrites it).'], [$dry['files'][0]['status'], $dry['files'][0]['message']]);
        $forced = $this->converter()->run([$this->dir . '/couch/snippets/inc/earlier.html'], true, false, true, true);
        self::assertSame('written', $forced['files'][0]['status']);
        self::assertSame('legacy', $this->get('couch/snippets/other/legacy.html'));
        // what has a Twig version and is named by no file in use
        self::assertSame(['couch/snippets/inc/earlier.html', 'couch/snippets/inc/main.html', 'couch/snippets/inc/new.html'], $report['unreferenced']);
    }

    public function testASnippetThatALegacyFileStillEmbedsIsInUse(): void
    {
        $this->put('couch/snippets/inc/part.html', 'part');
        $this->put('index.php', "<?php require_once( 'couch/cms.php' ); ?>\n<cms:embed 'inc/part.html' />\n<?php COUCH::invoke(); ?>");

        $report = $this->converter()->run([$this->dir . '/couch/snippets/inc'], true);
        self::assertSame([], $report['unreferenced']);

        // once the page file is converted as well, nothing names the legacy snippet any more
        $report = $this->converter()->run([$this->dir . '/index.php'], true);
        self::assertSame(['couch/snippets/inc/part.html'], $report['unreferenced']);
        self::assertSame("{{ embed('inc/part.twig') -}}\n", $this->get('couch/snippets/pages/index.twig'));
        self::assertSame("<?php require_once( 'couch/cms.php' ); COUCH::render( 'pages/index.twig' );\n", $this->get('index.php'));
    }

    public function testTheWholeSiteMeansItsTemplatesNotTheCodeOfCouch(): void
    {
        $this->put('index.php', "<?php require_once( 'couch/cms.php' ); ?>\nhome\n<?php COUCH::invoke(); ?>");
        $this->put('sub/about.php', "<?php require_once( '../couch/cms.php' ); ?>\nabout\n<?php COUCH::invoke(); ?>");
        $this->put('couch/snippets/part.html', 'part');
        $code = "<?php\n// writes: require_once( 'couch/cms.php' ); COUCH::render( 'pages/x.twig' );\n";
        $this->put('src/Code.php', $code);
        $this->put('vendor/pkg/code.php', $code);
        $this->put('couch/admin.php', $code);
        $this->put('helper.php', "<?php // cms.php is named here, and COUCH::invoke( too\n");

        $report = $this->converter()->run([$this->dir], true);

        self::assertSame(
            ['couch/snippets/part.html' => 'written', 'index.php' => 'written', 'sub/about.php' => 'written'],
            array_column($report['files'], 'status', 'source'),
        );
        self::assertSame($code, $this->get('src/Code.php'));
        self::assertSame("<?php require_once( '../couch/cms.php' ); COUCH::render( 'pages/sub/about.twig' );\n", $this->get('sub/about.php'));
        self::assertSame([], $report['runtime']);
    }

    public function testTwoFilesThatWouldBecomeTheSameTwigFile(): void
    {
        $this->put('couch/snippets/x/part.html', 'a');
        $this->put('couch/snippets/x/part.inc', 'b');

        $report = $this->converter()->run([$this->dir . '/couch/snippets/x'], true);

        self::assertSame(['written', 'failed'], array_column($report['files'], 'status'));
        self::assertStringContainsString('"x/part.html" would become x/part.twig as well', $report['files'][1]['message']);
        self::assertSame('a', $this->get('couch/snippets/x/part.twig'));
    }

    public function testWhatTwigRefusesIsNotWritten(): void
    {
        $this->put('couch/snippets/x/part.html', 'a');
        $converter = new Converter($this->dir, $this->dir . '/couch/snippets', $this->dir . '/couch', $this->dir . '/storage/template-backup', new Dialect(static fn(): bool => true), static fn(): string => 'line 1: nope');

        $report = $converter->run([$this->dir . '/couch/snippets/x'], true);

        self::assertSame('failed', $report['files'][0]['status']);
        self::assertStringContainsString('Twig does not accept what the converter wrote (line 1: nope)', $report['files'][0]['message']);
        self::assertFileDoesNotExist($this->dir . '/couch/snippets/x/part.twig');
    }

    public function testOtherFilesNameTheLegacySnippetIfItsTwigVersionIsRefusedOrCannotBeWritten(): void
    {
        $this->put('couch/snippets/x/bad.html', 'BAD<cms:set my-name=\'1\' />');
        $this->put('couch/snippets/x/main.html', "<cms:embed 'x/bad.html' /><cms:show my-name />");
        $check = static fn(string $code): ?string => str_starts_with($code, 'BAD') ? 'nope' : null;
        $converter = new Converter($this->dir, $this->dir . '/couch/snippets', $this->dir . '/couch', $this->dir . '/storage/template-backup', new Dialect(static fn(): bool => true), $check);

        $report = $converter->run([$this->dir . '/couch/snippets/x'], true);

        self::assertSame(['failed', 'written'], array_column($report['files'], 'status'));
        self::assertSame("{{ embed('x/bad.html') }}{{ var('my-name')|raw }}", $this->get('couch/snippets/x/main.twig'));
        self::assertNotContains('couch/snippets/x/bad.html', $report['unreferenced']);

        $this->put('couch/snippets/closed/part.html', 'part');
        $this->put('couch/snippets/open.html', "<cms:embed 'closed/part.html' />");
        chmod($this->dir . '/couch/snippets/closed', 0o550);
        try {
            $report = $this->converter()->run([$this->dir . '/couch/snippets/closed', $this->dir . '/couch/snippets/open.html'], true);
        } finally {
            chmod($this->dir . '/couch/snippets/closed', 0o750);
        }
        self::assertSame(['failed', 'written'], array_column($report['files'], 'status'));
        self::assertSame("{{ embed('closed/part.html') }}", $this->get('couch/snippets/open.twig'));
    }

    public function testAPageFileThatCannotBeWrittenLeavesNoTwigFileBehind(): void
    {
        $legacy = "<?php require_once( 'couch/cms.php' ); ?>\nhome\n<?php COUCH::invoke(); ?>";
        $this->put('index.php', $legacy);
        chmod($this->dir . '/index.php', 0o440);
        $report = $this->converter()->run([$this->dir . '/index.php'], true);
        self::assertSame('failed', $report['files'][0]['status']);
        self::assertFileDoesNotExist($this->dir . '/couch/snippets/pages/index.twig');

        chmod($this->dir . '/index.php', 0o644);
        chmod($this->dir . '/couch/snippets', 0o755);
        $report = $this->converter()->run([$this->dir . '/index.php'], true);
        self::assertSame('written', $report['files'][0]['status']);

        // what the web server could read before it can read now; the originals are nobody else's business
        clearstatcache();
        self::assertSame(0o755, fileperms($this->dir . '/couch/snippets/pages') & 0o777);
        self::assertSame(0o644, fileperms($this->dir . '/couch/snippets/pages/index.twig') & 0o777);
        self::assertSame(0o750, fileperms($this->dir . '/storage/template-backup') & 0o777);

        // a Twig file left over from somewhere else: the page is not done
        $this->put('index.php', $legacy);
        $report = $this->converter()->run([$this->dir . '/index.php'], true);
        self::assertSame('exists', $report['files'][0]['status']);
        self::assertStringContainsString('the page file still holds the legacy template', $report['files'][0]['message']);
    }

    public function testALaterRunDoesNotTakeOneSnippetForAnother(): void
    {
        $this->put('couch/snippets/x/part.html', 'HTML-PART');
        $this->put('couch/snippets/x/part.inc', 'INC-PART');
        $this->put('couch/snippets/main.html', "<cms:embed 'x/part.inc' /><cms:embed 'x/part.html' />");
        $this->converter()->run([$this->dir . '/couch/snippets/x'], true);

        $report = $this->converter()->run([$this->dir . '/couch/snippets/main.html'], true);

        self::assertSame("{{ embed('x/part.inc') }}{{ embed('x/part.html') }}", $this->get('couch/snippets/main.twig'));
        self::assertStringContainsString('"x/part.inc" and another legacy file share the name of their Twig version', $report['files'][0]['notes'][0]['message']);
        self::assertSame(['couch/snippets/main.html'], $report['unreferenced']);
    }

    public function testAFileThatIsConvertedAgainKeepsTheNamesOfTheFirstRun(): void
    {
        $this->put('couch/snippets/x/set.html', "<cms:set list-title='Hello' /><cms:embed 'x/show.html' />");
        $this->put('couch/snippets/x/show.html', '<cms:show list-title />');
        $this->converter()->run([$this->dir . '/couch/snippets/x'], true);
        self::assertSame('{{ list_title|raw }}', $this->get('couch/snippets/x/show.twig'));

        $report = $this->converter()->run([$this->dir . '/couch/snippets/x/show.html'], true, true, true, true);
        // (--exact marks the file for the formatter; Twig drops the comment with its line break)
        self::assertSame(['written', "{# djlint:off #}\n{{ list_title|raw }}"], [$report['files'][0]['status'], $report['files'][0]['twig']]);

        $this->converter()->run([$this->dir . '/couch/snippets/x'], true, true, true, true);
        self::assertSame("{# djlint:off #}\n{% set list_title = 'Hello' %}{{ embed('x/show.twig') }}", $this->get('couch/snippets/x/set.twig'));
    }

    public function testNamesThatCouchOrTheCodeOfTheSiteUsesStay(): void
    {
        $this->put('couch/addons/mine/mine.php', "<?php \$CTX->set( 'both-ways', 'x' ); \$FUNCS->embed( 'x/box.html' );");
        $this->put('couch/snippets/x/box.html', 'box');
        $this->put('couch/snippets/x/a.html', "<cms:set both-ways='1' /><cms:set mine-only='1' /><cms:show both-ways /><cms:show mine-only /><cms:show addon-title /><cms:show frm_your-name /><cms:show k_error_your-name />");

        $report = $this->converter()->run([$this->dir . '/couch/snippets/x'], true);

        self::assertSame(
            "{% do set_var('both-ways', '1') %}{% set mine_only = '1' %}{{ var('both-ways')|raw }}{{ mine_only|raw }}{{ var('addon-title')|raw }}{{ var('frm_your-name')|raw }}{{ var('k_error_your-name')|raw }}",
            $this->get('couch/snippets/x/a.twig'),
        );
        self::assertSame(['couch/snippets/x/a.html'], $report['unreferenced']);
        self::assertSame([], $report['runtime']);
    }

    public function testAnArrayInAConditionIsNamed(): void
    {
        $this->put('couch/snippets/a.html', "<cms:set arr='[1,2]' is_json='1' /><cms:if arr>T</cms:if><cms:if arr==''>E</cms:if>");
        $notes = $this->converter()->run([$this->dir . '/couch/snippets/a.html'])['files'][0]['notes'];

        self::assertCount(1, array_filter($notes, static fn(array $note): bool => str_contains($note['message'], '"arr" holds an array and stands in a condition')));
    }

    public function testAFieldThatHoldsHtmlNeedsNoRawUnlessTheNameIsUsedForSomethingElse(): void
    {
        $this->put('page.php', "<?php require_once('couch/cms.php'); ?><cms:template><cms:editable name='body' type='richtext' /><cms:editable name='lead' type='nicedit' /><cms:editable name='note' type='richtext' /><cms:editable name='plain' type='text' /></cms:template><?php COUCH::invoke(); ?>");
        $this->put('other.php', "<?php require_once('couch/cms.php'); ?><cms:template><cms:editable name='lead' type='text' /></cms:template><cms:set note='x' /><?php COUCH::invoke(); ?>");
        $this->put('couch/snippets/show.html', '<cms:show body />|<cms:show lead />|<cms:show note />|<cms:show plain />');

        $report = $this->converter()->run([$this->dir . '/couch/snippets/show.html']);

        self::assertSame('{{ body }}|{{ lead|raw }}|{{ note|raw }}|{{ plain|raw }}', $report['files'][0]['twig']);
        self::assertFileDoesNotExist($this->dir . '/couch/snippets/show.twig');
    }

    public function testPageFiles(): void
    {
        $page = PageFile::read("<?php require_once( 'couch/cms.php' ); ?>\r\n<h1>x</h1>\r\n<?php COUCH::invoke(); ?>\r\n");
        self::assertNotNull($page);
        self::assertSame("<h1>x</h1>\n", $page->body);
        self::assertSame(1, $page->offset);
        self::assertSame("<?php require_once( 'couch/cms.php' ); COUCH::render( 'pages/a.twig' );\n", $page->stub('pages/a.twig'));

        $other = PageFile::read("\xEF\xBB\xBF<?php\n  require_once dirname(__FILE__) . '/../couch/cms.php';\n?>\n<?xml version=\"1.0\"?><a/><?php COUCH::invoke( K_IGNORE_CONTEXT ); ?>");
        self::assertNotNull($other);
        self::assertSame('<?xml version="1.0"?><a/>', $other->body);
        self::assertSame(3, $other->offset);
        self::assertSame("<?php require_once dirname(__FILE__) . '/../couch/cms.php'; COUCH::render( 'pages/a.twig', K_IGNORE_CONTEXT );\n", $other->stub('pages/a.twig'));

        // PHP of the site's own in front of the template stays in the page file, on lines of its own
        // (a comment with two slashes ends at the closing tag: the call behind it must not end up in the comment)
        $prolog = PageFile::read("<?php \nrequire_once( 'couch/cms.php' ); \nheader(\"Content-Security-Policy: default-src 'self'\"); // CSP ?>\n<h1>x</h1><?php COUCH::invoke(); ?>");
        self::assertNotNull($prolog);
        self::assertSame('<h1>x</h1>', $prolog->body);
        self::assertSame(3, $prolog->offset);
        self::assertSame(3, $prolog->prologLine);
        self::assertSame(
            "<?php require_once( 'couch/cms.php' );\nheader(\"Content-Security-Policy: default-src 'self'\"); // CSP\nCOUCH::render( 'pages/a.twig' );\n",
            $prolog->stub('pages/a.twig'),
        );
        $semicolon = PageFile::read("<?php require_once( 'couch/cms.php' ); \$s = '?>'; header('X-A: 1') /* last */ ?>x<?php COUCH::invoke(); ?>");
        self::assertNotNull($semicolon);
        self::assertSame('x', $semicolon->body);
        self::assertSame("<?php require_once( 'couch/cms.php' );\n\$s = '?>'; header('X-A: 1'); /* last */\nCOUCH::render( 'pages/a.twig' );\n", $semicolon->stub('pages/a.twig'));
        // the closing tag stands for a semicolon, behind a closing brace as well
        $closure = PageFile::read("<?php require_once( 'couch/cms.php' ); \$f = function () { return 1; } ?>x<?php COUCH::invoke(); ?>");
        self::assertNotNull($closure);
        self::assertSame("<?php require_once( 'couch/cms.php' );\n\$f = function () { return 1; };\nCOUCH::render( 'pages/a.twig' );\n", $closure->stub('pages/a.twig'));
        $block = PageFile::read("<?php require_once( 'couch/cms.php' ); if (\$a) { \$b = 1; } ?>x<?php COUCH::invoke(); ?>");
        self::assertNotNull($block);
        self::assertSame("<?php require_once( 'couch/cms.php' );\nif (\$a) { \$b = 1; };\nCOUCH::render( 'pages/a.twig' );\n", $block->stub('pages/a.twig'));
        // (without it the call would become the body of the if)
        $empty = PageFile::read("<?php require_once( 'couch/cms.php' ); if (\$a) ?>x<?php COUCH::invoke(); ?>");
        self::assertNotNull($empty);
        self::assertSame("<?php require_once( 'couch/cms.php' );\nif (\$a);\nCOUCH::render( 'pages/a.twig' );\n", $empty->stub('pages/a.twig'));
        foreach ([$prolog, $semicolon, $closure, $block, $empty] as $page) {
            \PhpToken::tokenize($page->stub('pages/a.twig'), TOKEN_PARSE); // (throws if the page file would not be PHP)
        }
        // a block that the template would have to close: the original is no PHP either
        self::assertNull(PageFile::read("<?php require_once( 'couch/cms.php' ); if (\$a) { ?>x<?php COUCH::invoke(); ?>"));

        // PHP of the site's own inside or behind the template: not for the converter
        self::assertNull(PageFile::read("<?php require_once( 'couch/cms.php' ); \$a = 1; ?>x<?php echo 1; ?>y<?php COUCH::invoke(); ?>"));
        self::assertNull(PageFile::read("<?php require_once( 'couch/cms.php' ); ?>x<?php echo 1; ?>y<?php COUCH::invoke(); ?>"));
        self::assertNull(PageFile::read("<?php require_once( 'couch/cms.php' ); ?>x<?php COUCH::invoke(); ?>y<?php echo 1;"));
        self::assertTrue(PageFile::isOne("<?php require_once( 'couch/cms.php' ); \$a = 1; ?>x<?php COUCH::invoke(); ?>"));
        self::assertFalse(PageFile::isOne('<?php echo 1;'));
        self::assertTrue(PageFile::isStub("<?php require_once( 'couch/cms.php' ); COUCH::render( 'pages/a.twig' );"));
    }

    private function converter(): Converter
    {
        return new Converter($this->dir, $this->dir . '/couch/snippets', $this->dir . '/couch', $this->dir . '/storage/template-backup', new Dialect(static fn(): bool => true));
    }

    private function put(string $path, string $content): void
    {
        $file = $this->dir . '/' . $path;
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0o750, true);
        }
        file_put_contents($file, $content);
    }

    private function get(string $path): string
    {
        return (string) file_get_contents($this->dir . '/' . $path);
    }
}
