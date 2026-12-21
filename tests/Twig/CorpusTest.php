<?php

declare(strict_types=1);

namespace CouchCMS\Tests\Twig;

use CouchCMS\Tests\Support\Corpus;
use CouchCMS\Tests\Support\Response;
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

        $legacy = $this->request($case, 'eq.php?' . $query, $admin);
        $twig = $this->request($case, 'eq.php?m=twig&' . $query, $admin);

        self::assertSame(200, $legacy->status, 'legacy: ' . self::clean($legacy));
        self::assertSame(200, $twig->status, 'twig: ' . self::clean($twig));

        if (str_starts_with($case, 'exact/')) {
            self::assertNotSame('', trim($legacy->body));
            self::assertSame($legacy->body, self::withoutMode($twig->body));

            return;
        }

        $expected = self::html(self::clean($legacy));
        self::assertNotSame('', $expected, 'The legacy snippet produced no output');
        self::assertStringNotContainsString('ERROR', $expected);
        self::assertSame($expected, self::html(self::withoutMode(self::clean($twig))));
    }

    /**
     * White space next to an HTML tag is left out of the comparison. The two notations differ there by
     * rule: the legacy parser drops the line break behind every tag, Twig only the one behind {% … %}.
     */
    private static function html(string $html): string
    {
        $html = (string) preg_replace('~\s*(<[^<>]+>)\s*~', '$1', $html);

        // a token belongs to the visitor, and each request is made by a new one
        return (string) preg_replace('~\b[0-9a-f]{64}\b~', '[token]', $html);
    }

    /**
     * One request by a new visitor (what a request leaves in the session is not for the next one to find).
     * A case with a file "<case>.post" is requested with these form fields.
     */
    private function request(string $case, string $path, bool $admin): Response
    {
        self::$site->newVisitor();
        if ($case === 'addons/cart') {
            // something to show: the visitor has put two blue cups into the cart
            $id = self::$site->value("SELECT p.id FROM couch_pages p JOIN couch_templates t ON t.id = p.template_id WHERE t.name = 'products.php' AND p.page_name = 'tasse'");
            self::$site->post('cart.php?kcart_action=1', ['pp_id' => (string) $id, 'on0' => 'Farbe', 'os0' => '1', 'qty' => '2']);
        }

        $post = Corpus::DIR . '/cases/' . $case . '.post';
        if (!is_file($post)) {
            return self::$site->get($path, $admin);
        }
        $fields = json_decode((string) file_get_contents($post), true, 8, JSON_THROW_ON_ERROR);
        self::assertIsArray($fields);
        // a form that changes data carries a token: fetch the form first, like a browser
        if (preg_match('~name="k_nonce"[^>]*value="([^"]+)"~', self::$site->get($path, $admin)->body, $m) === 1) {
            $fields['k_nonce'] = $m[1];
        }

        return self::$site->post($path, array_map(static fn(mixed $value): string => is_scalar($value) ? (string) $value : '', $fields), $admin);
    }

    /** Links to the current page carry the switch that selects the notation: it is not part of the result. */
    private static function withoutMode(string $html): string
    {
        return str_replace(['m=twig&amp;', 'm=twig&', 'm%3Dtwig%26'], '', $html);
    }
}
