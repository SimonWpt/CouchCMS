<?php

declare(strict_types=1);

namespace CouchCMS\Tests\Twig;

use CouchCMS\Tests\Support\Corpus;
use CouchCMS\Tests\Support\TwigTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The equivalence corpus: every case in tests/Twig/corpus/cases is one snippet written twice, in the legacy
 * notation (.html) and in Twig (.twig). Both have to give the same page. The cases in "exact" are those
 * where white space is part of the result (a mail body, CSV, JSON, <pre>): they are compared byte for byte.
 * In the other cases runs of white space count as one blank, and white space next to an HTML tag not at all.
 * The cases in "admin" are rendered for a logged-in super-admin.
 */
final class CorpusTest extends TwigTestCase
{
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        Corpus::install(self::$site);
    }

    /** @return iterable<string, array{string}> */
    public static function cases(): iterable
    {
        foreach (Corpus::cases() as $case) {
            yield $case => [$case];
        }
    }

    #[DataProvider('cases')]
    public function testBothNotationsGiveTheSamePage(string $case): void
    {
        self::assertFileExists(Corpus::DIR . '/cases/' . $case . '.html', 'The case has no legacy twin');
        $admin = str_starts_with($case, 'admin/');
        $query = 'c=corpus/' . $case . '&x=7&name=' . rawurlencode('Tom & <Jerry>') . '&k_hid_suche=suche&farbe=r';

        $legacy = Corpus::request(self::$site, $case, 'eq.php?' . $query, $admin);
        $twig = Corpus::request(self::$site, $case, 'eq.php?m=twig&' . $query, $admin);

        self::assertSame(200, $legacy->status, 'legacy: ' . self::clean($legacy));
        self::assertSame(200, $twig->status, 'twig: ' . self::clean($twig));

        if (str_starts_with($case, 'exact/')) {
            self::assertNotSame('', trim($legacy->body));
            self::assertSame($legacy->body, Corpus::withoutMode($twig->body));

            return;
        }

        $expected = Corpus::html(self::clean($legacy));
        self::assertNotSame('', $expected, 'The legacy snippet produced no output');
        self::assertStringNotContainsString('ERROR', $expected);
        self::assertSame($expected, Corpus::html(Corpus::withoutMode(self::clean($twig))));
    }
}
