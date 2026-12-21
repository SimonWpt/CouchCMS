<?php

declare(strict_types=1);

namespace CouchCMS\Tests\Twig;

use CouchCMS\Template\Twig\FormatConfig;
use CouchCMS\Tests\Support\Corpus;
use CouchCMS\Tests\Support\TwigTestCase;

/**
 * `bin/couch template:format-config`, and djLint with the configuration it writes: formatting the Twig files
 * of the corpus - those written by hand and those the converter wrote - must not change a page.
 *
 * djLint is a Python tool and not part of the fork: the test that needs it is skipped where there is none.
 */
final class FormatterTest extends TwigTestCase
{
    private const string FOLDERS = 'couch/snippets/fmt';

    /**
     * The cases in which a blank comes or goes. Twig drops the line break behind {% … %}, so two lines that
     * each hold such a tag have nothing between them - until the second one is indented. And djLint indents
     * the text in nl2br, unless a comment keeps it from that (which the converter writes, "hand/" does not).
     */
    private const array BLANKS = ['hand/addons/dbf', 'hand/core/pages', 'hand/core/text', 'conv/addons/dbf', 'conv/core/pages'];

    protected function tearDown(): void
    {
        @unlink(self::$site->dir . '/.djlintrc');
        parent::tearDown();
    }

    /** @return array<array-key, mixed> */
    private static function settings(): array
    {
        $settings = json_decode((string) file_get_contents(self::$site->dir . '/.djlintrc'), true, 32, JSON_THROW_ON_ERROR);
        self::assertIsArray($settings);

        return $settings;
    }

    public function testTheConfigurationKnowsTheTagsOfTheSite(): void
    {
        self::$site->write('couch/snippets/fmt-off/mail.twig', "{# djlint:off #}\nHello\n");
        $first = self::$site->cli(['template:format-config', '--indent=2']);
        self::assertSame(0, $first['code'], $first['out'] . $first['err']);
        $settings = self::settings();
        self::assertSame(2, $settings['indent']);
        self::assertIsString($settings['custom_blocks']);
        $blocks = explode(',', $settings['custom_blocks']);

        $registered = json_decode(self::$site->get('tags.php')->body, true, 4, JSON_THROW_ON_ERROR);
        self::assertIsArray($registered);
        foreach (array_diff(array_filter($registered, is_string(...)), ['twig_part']) as $tag) { // (that one is internal)
            self::assertContains('cms_' . $tag, $blocks);
        }
        // core, an addon, and what Couch keeps under another name
        self::assertSame([], array_diff(['pages', 'editable', 'show_repeatable', 'pp_cart_form', 'while', 'cms_if', 'cms_extends'], $blocks));
        // the words of Twig stay Twig's: djLint would take {% set x = 1 %} for a block that never ends
        self::assertSame([], array_intersect(['if', 'else', 'set', 'block', 'extends', 'embed', 'k_if', 'cms_k_if'], $blocks));
        self::assertIsArray($settings['extend_exclude']);
        self::assertContains('couch/snippets/fmt\-off/mail\.twig$ # djlint:off', $settings['extend_exclude']);

        // a second run is stable
        $before = file_get_contents(self::$site->dir . '/.djlintrc');
        $second = self::$site->cli(['template:format-config']);
        self::assertSame(0, $second['code'], $second['err']);
        self::assertStringContainsString('is up to date', $second['out']);
        self::assertSame($before, file_get_contents(self::$site->dir . '/.djlintrc'));

        // a tag of the site, and a file that is not kept from the formatter any more
        $kfunctions = self::$site->dir . '/couch/addons/kfunctions.php';
        $code = (string) file_get_contents($kfunctions);
        self::$site->write('couch/snippets/fmt-off/mail.twig', "Hello\n");

        try {
            file_put_contents($kfunctions, $code . "\n\$FUNCS->register_tag( 'my_box', function( \$params, \$node ){ return ''; } );\n");
            self::assertSame(0, self::$site->cli(['template:format-config'])['code']);
        } finally {
            file_put_contents($kfunctions, $code);
        }
        self::assertStringContainsString(',my_box,', (string) file_get_contents(self::$site->dir . '/.djlintrc'));
        self::assertStringNotContainsString('fmt\\\\-off', (string) file_get_contents(self::$site->dir . '/.djlintrc'));
    }

    public function testMistakesLeaveTheFileAlone(): void
    {
        self::$site->write('.djlintrc', '{"indent": 4,}');
        $broken = self::$site->cli(['template:format-config']);
        self::assertSame(1, $broken['code']);
        self::assertStringContainsString('.djlintrc is not valid JSON', $broken['err']);
        self::assertSame('{"indent": 4,}', file_get_contents(self::$site->dir . '/.djlintrc'));

        self::assertSame(1, self::$site->cli(['template:format-config', '--indent=x'])['code']);
    }

    public function testFormattingDoesNotChangeAPage(): void
    {
        if (!self::hasDjlint()) {
            self::markTestSkipped('djLint is not on the PATH: whether formatting changes a page was not tested.');
        }
        Corpus::install(self::$site);
        $cases = Corpus::cases();
        $source = Corpus::DIR . '/cases/';
        foreach (['hand', 'conv'] as $kind) {
            foreach ([...$cases, 'core/_part'] as $case) {
                $extension = $kind === 'hand' ? '.twig' : '.html';
                $code = str_replace('corpus/', 'fmt/' . $kind . '/', (string) file_get_contents($source . $case . $extension));
                if ($kind === 'hand' && str_starts_with($case, 'exact/')) {
                    $code = FormatConfig::OFF . "\n" . $code;
                }
                self::$site->write(self::FOLDERS . '/' . $kind . '/' . $case . $extension, $code);
                if ($case === 'core/_part') {
                    self::$site->write(self::FOLDERS . '/' . $kind . '/' . $case . '.html', (string) file_get_contents($source . $case . '.html'));
                }
            }
        }
        foreach ([['core', 'addons', 'admin'], ['exact', '--exact']] as $parts) {
            $converted = self::$site->cli(['template:convert', '--write', ...array_map(static fn(string $part): string => $part[0] === '-' ? $part : 'fmt/conv/' . $part, $parts)]);
            self::assertSame(0, $converted['code'], $converted['out'] . $converted['err']);
        }

        $before = self::pages($cases);
        $sources = self::sources();
        self::assertSame(0, self::$site->cli(['template:format-config'])['code']);
        self::format();
        $formatted = self::sources();
        self::format();
        self::assertSame($formatted, self::sources(), 'Formatting twice gives the same files');

        $changed = array_keys(array_diff_assoc($formatted, $sources));
        self::assertGreaterThan(10, count($changed), 'djLint had something to do');
        self::assertSame([], array_filter($changed, static fn(string $file): bool => str_contains($file, '/exact/')), 'The files with exact content are left alone');
        self::assertSame(0, self::$site->cli(['template:lint', 'fmt'])['code']);

        // (a compiled template is renewed when its file has another time stamp)
        clearstatcache();
        foreach (self::pages($cases) as $case => $page) {
            $message = $case . "\n" . $formatted[$case . '.twig'];
            if (in_array($case, self::BLANKS, true)) {
                self::assertSame(preg_replace('~\s+~', '', $before[$case]), preg_replace('~\s+~', '', $page), $message);
                self::assertLessThanOrEqual(2, abs(substr_count($before[$case], ' ') - substr_count($page, ' ')), $message);
            } else {
                self::assertSame($before[$case], $page, $message);
            }
        }
    }

    private static function hasDjlint(): bool
    {
        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $folder) {
            if (is_executable($folder . '/djlint')) {
                return true;
            }
        }

        return false;
    }

    private static function format(): void
    {
        $proc = proc_open(['djlint', '--reformat', '--quiet', '--warn', self::FOLDERS], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, self::$site->dir);
        self::assertIsResource($proc);
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($proc), $out);
        self::assertStringNotContainsString('Warning', $out, 'djLint understands every setting');
    }

    /** @return array<string, string> The Twig files, by their name below "fmt" */
    private static function sources(): array
    {
        $root = self::$site->dir . '/' . self::FOLDERS . '/';
        $sources = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'twig') {
                $sources[substr($file->getPathname(), strlen($root))] = (string) file_get_contents($file->getPathname());
            }
        }
        ksort($sources);

        return $sources;
    }

    /**
     * @param list<string> $cases
     * @return array<string, string>
     */
    private static function pages(array $cases): array
    {
        $pages = [];
        foreach (['hand', 'conv'] as $kind) {
            foreach ($cases as $case) {
                $response = Corpus::request(self::$site, $case, 'eq.php?m=twig&c=fmt/' . $kind . '/' . $case . '&x=7&name=' . rawurlencode('Tom & <Jerry>') . '&k_hid_suche=suche&farbe=r', str_starts_with($case, 'admin/'));
                self::assertSame(200, $response->status, $kind . '/' . $case . ': ' . self::clean($response));
                $pages[$kind . '/' . $case] = str_starts_with($case, 'exact/') ? $response->body : Corpus::html(self::clean($response));
            }
        }

        return $pages;
    }
}
