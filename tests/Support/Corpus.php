<?php

declare(strict_types=1);

namespace CouchCMS\Tests\Support;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

/**
 * The site the equivalence corpus runs on (tests/Twig/corpus/site) and its cases
 * (tests/Twig/corpus/cases: every case is a snippet in the legacy notation and its twin in Twig).
 */
final class Corpus
{
    public const string DIR = __DIR__ . '/../Twig/corpus';

    private static bool $installed = false;

    public static function install(TestSite $site): void
    {
        if (self::$installed) {
            return;
        }
        self::$installed = true;
        Fixtures::install($site);

        // the cart sells the pages of products.php
        $cart = $site->dir . '/couch/addons/cart/config.php';
        file_put_contents($cart, str_replace("\$pp['tpl_products'] = 'index.php';", "\$pp['tpl_products'] = 'products.php';", (string) file_get_contents($cart), $count));
        if ($count !== 1) {
            throw new RuntimeException('The cart configuration does not name its products template the expected way');
        }

        foreach (self::files(self::DIR . '/site') as $relative => $file) {
            $site->write($relative, (string) file_get_contents($file));
        }
        foreach (self::files(self::DIR . '/cases') as $relative => $file) {
            $site->write('couch/snippets/corpus/' . $relative, (string) file_get_contents($file));
        }
        foreach (self::files(self::DIR . '/pages') as $relative => $file) {
            $site->write('couch/snippets/corpus-pages/' . $relative, (string) file_get_contents($file));
        }

        foreach (['corpus.php', 'nested.php', 'products.php', 'cart.php', 'checkout.php', 'routed.php'] as $template) {
            $site->visitAsAdmin($template);
        }
        $seeded = $site->get('corpus-seed.php', true);
        if (str_contains($seeded->body, 'SEED-ERROR') || preg_match('~SEEDED=[4-9]/[4-9]/[2-9]~', $seeded->body) !== 1) {
            throw new RuntimeException('Seeding the corpus failed: ' . substr($seeded->html(), 0, 800) . ' | ' . implode(' | ', $site->phpErrors()));
        }

        // one comment (an admin's comment is approved at once; there may be only one per IP in five minutes)
        if ((int) $site->value('SELECT COUNT(*) FROM couch_comments c JOIN couch_pages p ON p.id = c.page_id WHERE p.page_name = ?', ['dackel']) === 0) {
            $id = $site->value("SELECT p.id FROM couch_pages p JOIN couch_templates t ON t.id = p.template_id WHERE t.name = 'corpus.php' AND p.page_name = 'dackel'");
            $posted = $site->post('corpus.php?p=' . $id, [
                'k_author' => 'Tester',
                'k_email' => 'tester@example.org',
                'k_comment' => "Ein <b>guter</b> Hund.\nZweite Zeile & mehr.",
                'k_hid_kformname0' => 'kformname0',
            ], true);
            if (!str_contains($posted->url, '#comment-')) {
                throw new RuntimeException('The comment of the corpus was not stored: ' . substr($posted->html(), 0, 400));
            }
        }
        $site->phpErrors();
    }

    /**
     * White space next to an HTML tag is left out of the comparison. The two notations differ there by
     * rule: the legacy parser drops the line break behind every tag, Twig only the one behind {% … %}.
     */
    public static function html(string $html): string
    {
        $html = (string) preg_replace('~\s*(<[^<>]+>)\s*~', '$1', $html);

        // a token belongs to the visitor, and each request is made by a new one
        return (string) preg_replace('~\b[0-9a-f]{64}\b~', '[token]', $html);
    }

    /**
     * One request by a new visitor (what a request leaves in the session is not for the next one to find).
     * A case with a file "<case>.post" is requested with these form fields.
     */
    public static function request(TestSite $site, string $case, string $path, bool $admin): Response
    {
        $site->newVisitor();
        if ($case === 'addons/cart') {
            // something to show: the visitor has put two blue cups into the cart
            $id = $site->value("SELECT p.id FROM couch_pages p JOIN couch_templates t ON t.id = p.template_id WHERE t.name = 'products.php' AND p.page_name = 'tasse'");
            $site->post('cart.php?kcart_action=1', ['pp_id' => (string) $id, 'on0' => 'Farbe', 'os0' => '1', 'qty' => '2']);
        }

        $post = self::DIR . '/cases/' . $case . '.post';
        if (!is_file($post)) {
            return $site->get($path, $admin);
        }
        $fields = json_decode((string) file_get_contents($post), true, 8, JSON_THROW_ON_ERROR);
        if (!is_array($fields)) {
            throw new RuntimeException('The form fields of the case ' . $case . ' are not a list');
        }
        // a form that changes data carries a token: fetch the form first, like a browser
        if (preg_match('~name="k_nonce"[^>]*value="([^"]+)"~', $site->get($path, $admin)->body, $m) === 1) {
            $fields['k_nonce'] = $m[1];
        }

        return $site->post($path, array_map(static fn(mixed $value): string => is_scalar($value) ? (string) $value : '', $fields), $admin);
    }

    /** Links to the current page carry the switch that selects the notation: it is not part of the result. */
    public static function withoutMode(string $html): string
    {
        return str_replace(['m=twig&amp;', 'm=twig&', 'm%3Dtwig%26'], '', $html);
    }

    /** @return list<string> the names of the cases, e.g. "core/loops" */
    public static function cases(): array
    {
        $cases = [];
        foreach (self::files(self::DIR . '/cases') as $relative => $file) {
            if (str_ends_with($relative, '.twig') && !str_contains($relative, '/_')) {
                $cases[] = substr($relative, 0, -5);
            }
        }
        sort($cases);

        return $cases;
    }

    /** @return array<string, string> relative path => absolute path */
    private static function files(string $dir): array
    {
        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file instanceof SplFileInfo && $file->isFile()) {
                $files[str_replace('\\', '/', substr($file->getPathname(), strlen($dir) + 1))] = $file->getPathname();
            }
        }
        ksort($files);

        return $files;
    }
}
