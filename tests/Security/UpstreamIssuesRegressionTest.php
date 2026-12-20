<?php

declare(strict_types=1);

namespace CouchCMS\Tests\Security;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Guards for security reports filed against upstream CouchCMS whose fix lives in the legacy
 * code, where it cannot be exercised without a full installation. Issue #95 (the XSS filter)
 * is covered by LegacyXssFilterTest, the URL and host checks by SecurityPrimitivesTest.
 */
final class UpstreamIssuesRegressionTest extends TestCase
{
    private static function couch(string $file): string
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/couch/' . $file);
        self::assertIsString($source);

        return $source;
    }

    /** Upstream issue #126: the folder name of the gallery ends up in a script block. */
    public function testBulkUploadDialogEncodesTheFolderNameForUrlAndScript(): void
    {
        $dialog = self::couch('includes/plupload/upload.php');

        self::assertStringContainsString("'&fn='.rawurlencode( (string)\$fn )", $dialog);
        self::assertStringContainsString('url: <?php echo json_encode( $upload_link, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT', $dialog);
        self::assertStringNotContainsString("'<?php echo \$upload_link; ?>'", $dialog);
    }

    public function testFlashAndSilverlightUploadersAreGone(): void
    {
        $dir = dirname(__DIR__, 2) . '/couch/includes/plupload/';

        self::assertFileDoesNotExist($dir . 'Moxie.swf');
        self::assertFileDoesNotExist($dir . 'Moxie.xap');
        self::assertStringContainsString("runtimes: 'html5,html4'", self::couch('includes/plupload/upload.php'));
    }

    /** Upstream issue #127: the cart redirects to its own site only. */
    public function testCartRedirectIsConfinedToTheSite(): void
    {
        self::assertStringContainsString(
            "\$FUNCS->sanitize_url( trim((string)\$_GET['redirect']), '', 1 )",
            self::couch('addons/cart/cart.php'),
        );
    }

    /** Upstream issue #133: the site URL is never built from the raw Host header. */
    public function testSiteUrlIsBuiltFromACheckedHostOnly(): void
    {
        $header = self::couch('header.php');

        self::assertStringContainsString('$k_safe_host = $k_url_validator->resolveAllowedHost(', $header);
        self::assertStringContainsString('$url .= $k_safe_host;', $header);
        self::assertStringNotContainsString("\$url .= \$_SERVER['HTTP_HOST']", $header);
        // links in e-mails need a site URL that does not depend on the request at all
        self::assertStringContainsString('K_SITE_URL_IS_EXPLICIT', self::couch('forgotpassword.php'));
    }

    /** Markup has no business in a link: the query string reaches the templates with every tag as text. */
    public function testQueryStringIsSanitizedWithoutAnyAllowedTag(): void
    {
        self::assertStringContainsString("\$_GET = \$FUNCS->sanitize_deep( \$_GET, 'none' );", self::couch('header.php'));
        self::assertStringContainsString('$this->cleanXSS( $v, 0, $allowed_html_tags )', self::couch('functions.php'));
    }

    /** Third-party code of 2008-2010 that used to be bundled: gone, and nothing asks for it any more. */
    public function testOutdatedBundledLibrariesAreGone(): void
    {
        $couch = dirname(__DIR__, 2) . '/couch/';

        self::assertDirectoryDoesNotExist($couch . 'includes/securimage');   // captcha: CouchCMS\Security\Captcha
        self::assertDirectoryDoesNotExist($couch . 'includes/fileuploader'); // FCKeditor connector: MediaManagerController
        self::assertFileDoesNotExist($couch . 'addons/nicedit/nicedit.js');  // NicEdit: the richtext editor

        self::assertStringContainsString('new \\CouchCMS\\Security\\Captcha()', self::couch('captcha.php'));
        self::assertStringContainsString("\$k_media->storeUploadedFile( 'image', \$k_folder,", self::couch('uploader.php'));
        self::assertStringContainsString('KField::_render_richtext( $this,', self::couch('addons/nicedit/nicedit.php'));

        foreach (['captcha.php', 'uploader.php', 'upload.php', 'field.php', 'header.php', 'addons/nicedit/nicedit.php', 'theme/_system/includes/admin/main.js'] as $file) {
            $source = self::couch($file);
            self::assertStringNotContainsStringIgnoringCase('securimage', $source, $file);
            self::assertStringNotContainsString('fileuploader/', $source, $file);
            self::assertStringNotContainsString('nicEditor', $source, $file);
        }
    }

    /**
     * Stored values are unserialized without letting them name classes of their own choice:
     * with the Composer packages loaded, a crafted value could otherwise run code through
     * the destructor of some library class.
     */
    public function testEveryUnserializeCallRestrictsTheClasses(): void
    {
        $root = dirname(__DIR__, 2) . '/couch';
        $unrestricted = [];
        $calls = 0;

        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $source = (string) file_get_contents($file->getPathname());
            if (preg_match_all('/(?<![>\w$])unserialize\s*\(/', $source, $matches, PREG_OFFSET_CAPTURE) === false) {
                continue;
            }

            foreach ($matches[0] as [, $offset]) {
                if (preg_match('/function\s+$/', substr($source, max(0, $offset - 12), min(12, $offset))) === 1) {
                    continue; // the declaration of $FUNCS->unserialize()
                }

                ++$calls;
                $statement = substr($source, $offset, (int) strpos($source . ';', ';', $offset) - $offset);
                if (!str_contains($statement, "'allowed_classes'")) {
                    $line = substr_count($source, "\n", 0, $offset) + 1;
                    $unrestricted[] = substr($file->getPathname(), strlen($root) + 1) . ':' . $line;
                }
            }
        }

        self::assertGreaterThan(5, $calls, 'the scan no longer finds the calls it is meant to check');
        self::assertSame([], $unrestricted);
    }
}
