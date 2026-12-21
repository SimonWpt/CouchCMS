<?php

declare(strict_types=1);

namespace CouchCMS\Tests\Twig;

use CouchCMS\Tests\Support\Corpus;
use CouchCMS\Tests\Support\TwigTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The converter on the equivalence corpus: every legacy case is converted by `bin/couch template:convert`
 * and the result has to give the same page as the legacy file - byte for byte for the cases in "exact"
 * (converted with --exact), and once runs of white space count as one blank for the others.
 */
final class ConvertCorpusTest extends TwigTestCase
{
    /** @var array{code: int, out: string, err: string} */
    private static array $run;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        Corpus::install(self::$site);

        // a copy of the legacy half of the corpus: its Twig half is what the converter has to write
        $source = Corpus::DIR . '/cases';
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'html') {
                $relative = substr($file->getPathname(), strlen($source) + 1);
                self::$site->write('couch/snippets/conv/' . $relative, str_replace('corpus/', 'conv/', (string) file_get_contents($file->getPathname())));
            }
        }
        self::$run = self::$site->cli(['template:convert', 'conv/core', 'conv/addons', 'conv/admin', '--write']);
        $exact = self::$site->cli(['template:convert', 'conv/exact', '--write', '--exact']);
        self::$run = ['code' => max(self::$run['code'], $exact['code']), 'out' => self::$run['out'] . $exact['out'], 'err' => self::$run['err'] . $exact['err']];
    }

    public function testEveryFileIsConverted(): void
    {
        self::assertSame(0, self::$run['code'], self::$run['out'] . self::$run['err']);
        self::assertStringNotContainsString('[failed]', self::$run['out']);
        self::assertStringNotContainsString('kept:', self::$run['out'], 'Nothing in the corpus needs to stay legacy code');
        foreach (Corpus::cases() as $case) {
            self::assertFileExists(self::$site->dir . '/couch/snippets/conv/' . $case . '.twig');
        }
    }

    /** @return iterable<string, array{string}> */
    public static function cases(): iterable
    {
        foreach (Corpus::cases() as $case) {
            yield $case => [$case];
        }
    }

    #[DataProvider('cases')]
    public function testTheConvertedFileGivesTheSamePage(string $case): void
    {
        $admin = str_starts_with($case, 'admin/');
        $query = 'c=conv/' . $case . '&x=7&name=' . rawurlencode('Tom & <Jerry>') . '&k_hid_suche=suche&farbe=r';

        $legacy = Corpus::request(self::$site, $case, 'eq.php?' . $query, $admin);
        $twig = Corpus::request(self::$site, $case, 'eq.php?m=twig&' . $query, $admin);
        $converted = (string) file_get_contents(self::$site->dir . '/couch/snippets/conv/' . $case . '.twig');

        self::assertSame(200, $legacy->status, 'legacy: ' . self::clean($legacy));
        self::assertSame(200, $twig->status, 'twig: ' . self::clean($twig) . "\n" . $converted);
        self::assertSame([], self::$site->phpErrors(), $converted);

        if (str_starts_with($case, 'exact/')) {
            self::assertNotSame('', trim($legacy->body));
            self::assertSame($legacy->body, Corpus::withoutMode($twig->body), $converted);

            return;
        }

        $expected = Corpus::html(self::clean($legacy));
        self::assertNotSame('', $expected, 'The legacy snippet produced no output');
        if ($case === 'core/logic') {
            // The one difference that is meant: <cms:set> inside a tag was valid inside that tag only, Twig's
            // set is valid to the end of the request. The report names both places.
            self::assertStringContainsString('SCOPE=[|y]', $expected);
            self::assertStringContainsString('SHOW=[lokal|5|5]', $expected);
            $expected = str_replace(['SCOPE=[|y]', 'SHOW=[lokal|5|5]'], ['SCOPE=[x|y]', 'SHOW=[lokal|lokal|lokal]'], $expected);
            self::assertMatchesRegularExpression('~scope: line 11: "inner" is set inside <cms:repeat> and read behind it~', self::$run['out']);
            self::assertMatchesRegularExpression('~scope: line 17: "a" is set inside <cms:repeat> and has a value from outside of it as well~', self::$run['out']);
        }
        self::assertSame($expected, Corpus::html(Corpus::withoutMode(self::clean($twig))), $converted);
    }
}
