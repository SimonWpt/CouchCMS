<?php

declare(strict_types=1);

namespace CouchCMS\Tests\Twig;

use CouchCMS\Tests\Support\TwigTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Templates in which the two notations differ in a way that is easy to miss: each is converted by
 * `bin/couch template:convert` and has to give the same page as before. The second half is about the
 * command itself, on sites that are not as tidy as one would wish.
 */
final class ConvertCasesTest extends TwigTestCase
{
    private const string FORM = "<cms:form method='post' anchor='0' name='kontakt'><cms:input type='text' name='your-name' required='1' /><cms:input type='text' name='your-town' required='1' />"
        . '<cms:if k_success>[<cms:show frm_your-name />]</cms:if><cms:if k_error>(<cms:show k_error_your-town />)</cms:if></cms:form>';

    /** @var array{code: int, out: string, err: string} */
    private static array $run;

    /** @var array{code: int, out: string, err: string} */
    private static array $exact;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$site->write('couch/snippets/cases/part.html', '[<cms:show file />][<cms:show vars />][<cms:show context />]');
        self::$site->write('couch/snippets/cases/base.html', "HEAD<cms:block 'main'>base</cms:block>|<cms:block 'side'>side</cms:block>FOOT");
        self::$site->write('couch/snippets/cases/form.html', self::FORM);
        foreach (self::cases() as $name => [$legacy]) {
            self::$site->write('couch/snippets/cases/' . self::file($name) . '.html', $legacy);
        }
        foreach (self::exactCases() as $name => [$legacy]) {
            self::$site->write('couch/snippets/cases-exact/' . self::file($name) . '.html', $legacy);
        }
        self::$site->write('couch/snippets/cases/mail.html', "<div><cms:send_mail from='a@example.org' to='b@example.org' subject='S'>Name: <cms:show k_template_name />\n   Rest\n</cms:send_mail></div><cms:last_mail />");
        self::$run = self::$site->cli(['template:convert', 'cases', '--write']);
        self::$exact = self::$site->cli(['template:convert', 'cases-exact', '--write', '--exact']);
    }

    public static function tearDownAfterClass(): void
    {
        // the other classes look at what a run leaves in the backup folder
        foreach (glob(self::$site->dir . '/storage/template-backup/*/{bedingt,cshop}.php', GLOB_BRACE) ?: [] as $file) {
            unlink($file);
            @rmdir(dirname($file));
        }
        @rmdir(self::$site->dir . '/storage/template-backup');
    }

    /** @return iterable<string, array{string, string}> legacy template, the page */
    public static function cases(): iterable
    {
        yield 'extends takes the blocks that follow it' => ["<cms:extends 'cases/base.html' />\nlost\n<cms:block 'main'>child <cms:show k_template_name /></cms:block>\n", 'HEADchild eq.php|sideFOOT'];
        yield 'extends that is not the first tag does nothing' => ["a<cms:show k_template_name />\n<cms:extends 'cases/base.html' />b", 'aeq.phpb'];
        yield 'set drops the white space around a parameter' => ["<cms:set c=\"\n   <cms:if '0'>active</cms:if>\n\" /><cms:if c>TRUE<cms:else />FALSE</cms:if>", 'FALSE'];
        yield 'set drops the white space around what a loop gives' => ["<cms:set c=\"\n <cms:pages masterpage='news.php' page_name='nope'>\n x\n</cms:pages>\n\" /><cms:if c>TRUE<cms:else />FALSE</cms:if>", 'FALSE'];
        yield 'set drops the white space around a copied value' => ["<cms:set a=' x ' /><cms:set b=a />[<cms:show b />]", '[x]'];
        yield 'two empty values and a blank are nothing' => ['<cms:set n="<cms:show first /> <cms:show last />" /><cms:if n>TRUE<cms:else />FALSE</cms:if>', 'FALSE'];
        yield 'embed drops it as well, and takes any name' => ["<cms:set a=' x ' /><cms:embed 'cases/part.html' file=a vars='v' context='c' />", '[x][v][c]'];
        yield 'an array is copied as it is' => ["<cms:set arr='[1,2]' is_json='1' /><cms:set copy=arr /><cms:each copy><cms:show item />,</cms:each>", '1,2,'];
        yield 'not next to a comparison is 0 or 1' => ["<cms:set x='' /><cms:set y='1' /><cms:if x == \"<cms:not y />\">EQ<cms:else />NE</cms:if><cms:set x='0' /><cms:if x == \"<cms:not y />\">EQ<cms:else />NE</cms:if>", 'NEEQ'];
        yield 'a brace in front of an output' => ['id {<cms:show k_template_name />} end', 'id {eq.php} end'];
        yield 'a brace in front of a condition' => ['a {<cms:if k_template_name>color:red</cms:if>} b', 'a {color:red} b'];
        yield 'a brace at the end of a branch' => ['<cms:if k_template_name>x {</cms:if>y}', 'x {y}'];
        yield 'a tag inside the marks of another template language' => ['<p>{{ a }} mid {{<cms:show k_template_name />}} end</p>', '<p>{{ a }} mid {{eq.php}} end</p>'];
    }

    /** @return iterable<string, array{string, string}> */
    public static function exactCases(): iterable
    {
        yield 'show drops the white space around its parameter' => ['[<cms:show " <cms:show k_template_name /> " />]', '[eq.php]'];
        yield 'and keeps it between two values' => ['[<cms:show " <cms:show k_template_name /> <cms:show k_template_name /> " />]', '[eq.php eq.php]'];
        yield 'show drops the white space around a variable' => ["<cms:set a=' x ' />[<cms:show a />][<cms:show \"-<cms:show a />-\" />]<cms:set b=\"-<cms:show a />-\" /><cms:show b />", '[x][-x-]-x-'];
    }

    #[DataProvider('cases')]
    public function testTheConvertedFileGivesTheSamePage(string $legacy, string $page): void
    {
        $this->compare('cases/', (string) $this->dataName(), $page, self::$run);
    }

    #[DataProvider('exactCases')]
    public function testTheSameWithExact(string $legacy, string $page): void
    {
        $this->compare('cases-exact/', (string) $this->dataName(), $page, self::$exact);
    }

    public function testTheReportNamesWhatWasLeftOut(): void
    {
        self::assertSame(0, self::$run['code'], self::$run['out'] . self::$run['err']);
        self::assertStringContainsString('What stands outside of the <cms:block>s in a file with <cms:extends> is never shown and was left out.', self::$run['out']);
        self::assertStringContainsString('<cms:extends> works only as the first tag of a file.', self::$run['out']);
    }

    public function testFieldsOfAFormKeepTheNamesCouchGivesThem(): void
    {
        foreach (['eq.php?c=cases/form', 'eq.php?m=twig&c=cases/form'] as $url) {
            $sent = self::$site->post($url, ['k_hid_kontakt' => 'kontakt', 'your-name' => 'Anna', 'your-town' => 'Ulm']);
            self::assertStringContainsString('[Anna]', $sent->html(), $url . (string) file_get_contents(self::$site->dir . '/couch/snippets/cases/form.twig'));
            $refused = self::$site->post($url, ['k_hid_kontakt' => 'kontakt', 'your-name' => 'Anna']);
            self::assertMatchesRegularExpression('~\([^)]*required~i', $refused->html(), $url);
        }
    }

    public function testAMailAsPlainTextKeepsItsLines(): void
    {
        $legacy = self::$site->get('eq.php?c=cases/mail')->body;
        self::assertStringContainsString("\n\nName: eq.php   Rest\n", $legacy);
        self::assertStringContainsString("\n\nName: eq.php   Rest\n", self::$site->get('eq.php?m=twig&c=cases/mail')->body);
    }

    public function testTheAdminPanelStillBuildsItsJavaScriptFromAConvertedField(): void
    {
        $template = <<<'TPL'
            <?php require_once( 'couch/cms.php' ); ?>
            <cms:template title='Bedingt' clonable='1'>
                <cms:editable name='skills' type='checkbox' opt_values='CSS=css | PHP=php' />
                <cms:editable name='kind' type='dropdown' opt_values='A=a | B=b' />
                <cms:func _into='has_css' skills=''><cms:if "<cms:arr_val_exists 'css' in=skills />">show<cms:else />hide</cms:if></cms:func>
                <cms:func _into='not_a' kind=''><cms:if "<cms:not kind=='a' />">show<cms:else />hide</cms:if></cms:func>
                <cms:func _into='is_b' kind=''><cms:if kind=='b'>show<cms:else />hide</cms:if></cms:func>
                <cms:editable name='one' type='text' not_active=has_css />
                <cms:editable name='two' type='text' not_active=not_a />
                <cms:editable name='three' type='text' not_active=is_b />
            </cms:template>
            <?php COUCH::invoke(); ?>
            TPL;
        self::$site->write('bedingt.php', $template);
        self::$site->visitAsAdmin('bedingt.php');
        $before = $this->conditions();
        self::assertCount(3, $before, 'the legacy notation');
        self::assertStringContainsString("$.inArray('css', skills)!=-1", implode($before));

        $run = self::$site->cli(['template:convert', 'bedingt.php', '--write']);
        self::assertSame(0, $run['code'], $run['out'] . $run['err']);
        self::assertSame(2, substr_count($run['out'], 'kept: '), $run['out']);
        self::$site->visitAsAdmin('bedingt.php');
        self::assertSame($before, $this->conditions(), (string) file_get_contents(self::$site->dir . '/couch/snippets/pages/bedingt.twig'));
    }

    /** @return list<string> The conditions in the script of the edit form */
    private function conditions(): array
    {
        $list = self::$site->get('couch/?o=bedingt.php&q=list', true)->body;
        $link = preg_match('~\?o=bedingt\.php&(?:amp;)?q=create/[^"\'<\s]+~', $list, $m) === 1 ? $m[0] : '';
        self::assertNotSame('', $link, substr(strip_tags($list), 0, 400));
        $form = self::$site->get('couch/' . html_entity_decode($link), true)->body;
        preg_match_all('~^.*\bif\s*\(.*(?:inArray\(\'css|kind).*$~m', $form, $found);

        return array_map(trim(...), $found[0]);
    }

    public function testARichtextFieldOfAnExtendedFolderIsHtml(): void
    {
        self::$site->write('cfolder.php', "<?php require_once( 'couch/cms.php' ); ?><cms:template title='Ordner' clonable='1'><cms:editable name='cf_desc' type='richtext' /></cms:template><?php COUCH::invoke(); ?>");
        self::$site->write('cshop.php', "<?php require_once( 'couch/cms.php' ); ?><cms:template title='Laden' clonable='1' folder_masterpage='cfolder.php'><cms:folder name='obst' title='Obst' /></cms:template><cms:folders masterpage='cshop.php' include_custom_fields='1'>[<cms:show cf_desc />]</cms:folders><?php COUCH::invoke(); ?>");
        self::$site->visitAsAdmin('cfolder.php');
        self::$site->visitAsAdmin('cshop.php');
        $id = self::$site->value("SELECT f.id FROM couch_folders f JOIN couch_templates t ON t.id = f.template_id WHERE t.name = 'cshop.php'");
        self::assertNotSame('', $id);
        $this->pair('cases-seed', "<cms:db_persist _masterpage='cfolder.php' _mode='create' _invalidate_cache='0' k_page_title='o' k_page_name='folder-$id' cf_desc='<p>Saftig &amp; <b>frisch</b></p>'><cms:if k_error>SEED-ERROR <cms:show k_error /></cms:if></cms:db_persist>done", null);
        self::assertSame('done', $this->legacy('cases-seed', '', true));

        $legacy = self::clean(self::$site->get('cshop.php'));
        self::assertStringContainsString('[<p>Saftig &amp; <b>frisch</b></p>]', $legacy);
        $run = self::$site->cli(['template:convert', 'cshop.php', '--write']);
        self::assertSame(0, $run['code'], $run['out'] . $run['err']);
        self::assertStringContainsString('[{{ cf_desc }}]', (string) file_get_contents(self::$site->dir . '/couch/snippets/pages/cshop.twig'));
        self::assertSame($legacy, self::clean(self::$site->get('cshop.php')));
    }

    public function testASnippetThatFailsIsNotNamedByTheOthers(): void
    {
        self::$site->write('couch/snippets/broken/bad.html', "<cms:foo\n");
        self::$site->write('couch/snippets/broken/main.html', "<cms:if k_template_name>OK</cms:if><cms:embed 'broken/good.html' />");
        self::$site->write('couch/snippets/broken/good.html', 'good');
        $run = self::$site->cli(['template:convert', 'broken', '--write']);

        self::assertSame(1, $run['code']);
        self::assertStringContainsString('couch/snippets/broken/bad.html -> couch/snippets/broken/bad.twig [failed]', $run['out']);
        self::assertSame('OKgood', $this->twig('broken/main'));
    }

    public function testTheCommandCopesWithAnUnreadableFolderANumberAsANameAndThePageCache(): void
    {
        $dir = self::$site->dir;
        self::$site->write('couch/snippets/odd/plain.html', 'plain');
        self::$site->write('couch/snippets/404', 'not found');
        mkdir($dir . '/private');
        chmod($dir . '/private', 0o000);
        // what a visit of the home page at http://localhost/ would leave in the cache
        $cached = $dir . '/storage/cache/' . hash('sha256', 'http://localhost/') . '.json';
        file_put_contents($cached, (string) json_encode(['mime_type' => 'text/html', 'html' => 'My home page', 'cached_html' => 'My home page', 'res_code' => 200]));
        touch($cached, time() + 60);
        $restore = self::$site->configure(['K_USE_CACHE' => 1]);
        try {
            $run = self::$site->cli(['template:convert', 'odd/plain.html']);
            $number = self::$site->cli(['template:convert', '404']);
            $lint = self::$site->cli(['template:lint', 'broken/']);
        } finally {
            $restore();
            chmod($dir . '/private', 0o755);
            rmdir($dir . '/private');
            unlink($cached);
            unlink($dir . '/couch/snippets/404');
        }

        self::assertSame(0, $run['code'], $run['out'] . $run['err']);
        self::assertStringContainsString('couch/snippets/odd/plain.html -> couch/snippets/odd/plain.twig [converted]', $run['out']);
        self::assertSame(0, $number['code'], $number['out'] . $number['err']);
        self::assertStringContainsString('couch/snippets/404 -> couch/snippets/404.twig [converted]', $number['out']);
        self::assertStringNotContainsString('My home page', $lint['out'] . $lint['err']);
    }

    /** @param array{code: int, out: string, err: string} $run */
    private function compare(string $folder, string $name, string $page, array $run): void
    {
        $file = $folder . self::file($name);
        $converted = (string) @file_get_contents(self::$site->dir . '/couch/snippets/' . $file . '.twig');
        self::assertNotSame('', $converted, $run['out'] . $run['err']);

        $legacy = $this->legacy($file);
        self::assertSame($page, $legacy, 'the legacy notation');
        self::assertSame($legacy, $this->twig($file), $converted);
    }

    private static function file(string $name): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-');
    }
}
