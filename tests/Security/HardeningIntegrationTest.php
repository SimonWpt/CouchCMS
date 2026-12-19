<?php

declare(strict_types=1);

namespace CouchCMS\Tests\Security;

use CouchCMS\Security\CryptoService;
use CouchCMS\Security\PathGuard;
use CouchCMS\Security\SecurityHeaders;
use CouchCMS\Security\UrlValidator;
use PHPUnit\Framework\TestCase;

final class HardeningIntegrationTest extends TestCase
{
    public function testPathGuardBlocksSymlinkEscapeOutsideBaseDir(): void
    {
        $root = sys_get_temp_dir() . '/couchcms_sym_' . bin2hex(random_bytes(4));
        $base = $root . '/uploads';
        $outside = $root . '/outside.txt';

        mkdir($base, 0750, true);
        file_put_contents($outside, 'secret-data');

        $symlink = $base . '/escape.txt';
        $created = @symlink($outside, $symlink);
        if (!$created) {
            @unlink($outside);
            @rmdir($base);
            @rmdir($root);
            self::markTestSkipped('Symlinks are not permitted on this filesystem.');
        }

        try {
            self::assertNull(new PathGuard()->confine($base, 'escape.txt', true));
        } finally {
            @unlink($symlink);
            @unlink($outside);
            @rmdir($base);
            @rmdir($root);
        }
    }

    public function testCryptoServiceRejectsTruncatedAndLegacyPayloads(): void
    {
        $crypto = new CryptoService();
        $secret = $crypto->generateRandomKey(32);

        $cipher = $crypto->encrypt('sensitive-token', $secret);
        self::assertSame('sensitive-token', $crypto->decrypt($cipher, $secret));
        self::assertNull($crypto->decrypt(substr($cipher, 0, -4), $secret));
        self::assertNull($crypto->decrypt('invalid', $secret));
        self::assertNull($crypto->decrypt('!!!invalid-base64!!!', $secret));
    }

    public function testUrlValidatorRejectsDangerousSchemesAndControlCharacters(): void
    {
        $validator = new UrlValidator();
        $siteUrl = 'https://example.test/';

        $sanitizedCrlf = $validator->sanitizeUrl("https://example.test/\r\nSet-Cookie: a=b", $siteUrl, $siteUrl, true);
        self::assertStringNotContainsString("\r", $sanitizedCrlf);
        self::assertStringNotContainsString("\n", $sanitizedCrlf);
        self::assertSame($siteUrl, $validator->sanitizeUrl('data:text/html,<script>alert(1)</script>', $siteUrl, $siteUrl, false));
        self::assertSame($siteUrl, $validator->sanitizeUrl('vbscript:msgbox(1)', $siteUrl, $siteUrl, false));
        self::assertFalse($validator->isLocalUrl('https://example.test.attacker.invalid/', $siteUrl));
        self::assertTrue($validator->isLocalUrl('https://example.test/admin/index.php', $siteUrl));
    }

    public function testSecurityHeadersContainClickjackingAndNosniffDirectives(): void
    {
        $headers = SecurityHeaders::baseHeaders();

        self::assertSame('nosniff', $headers['X-Content-Type-Options'] ?? null);
        // same-origin framing: the admin-panel shows its own pages in iframes
        self::assertSame('SAMEORIGIN', $headers['X-Frame-Options'] ?? null);
        self::assertSame("frame-ancestors 'self'", $headers['Content-Security-Policy'] ?? null);
        self::assertArrayHasKey('Referrer-Policy', $headers);

        $noCache = SecurityHeaders::adminNoCacheHeaders();
        self::assertStringContainsString('no-store', $noCache['Cache-Control'] ?? '');
    }

    public function testHardenedLegacyEndpointsContainExpectedSecurityControls(): void
    {
        $couchDir = dirname(__DIR__, 2) . '/couch';

        $genDump = file_get_contents($couchDir . '/gen_dump.php');
        self::assertIsString($genDump);
        self::assertStringContainsString('exportTables', $genDump);
        self::assertStringContainsString('json_encode', $genDump);

        $restoreDump = file_get_contents($couchDir . '/restore_dump.php');
        self::assertIsString($restoreDump);
        self::assertStringContainsString('K_ACCESS_LEVEL_SUPER_ADMIN', $restoreDump);

        $fieldPhp = file_get_contents($couchDir . '/field.php');
        self::assertIsString($fieldPhp);
        self::assertStringContainsString('PathGuard())->confine', $fieldPhp);
        self::assertStringContainsString("\$this->k_type != 'captcha'", $fieldPhp);

        $userPhp = file_get_contents($couchDir . '/auth/user.php');
        self::assertIsString($userPhp);
        self::assertStringContainsString('admin_disabled_user_', $userPhp);
        self::assertStringContainsString('random_bytes(32)', $userPhp);
        self::assertStringContainsString('send_password_setup_email', $userPhp);

        $cartPhp = file_get_contents($couchDir . '/addons/cart/cart.php');
        self::assertIsString($cartPhp);
        // Cart actions are protected by an origin check: a per-session nonce cannot live in pages
        // that are served from the page cache to every visitor.
        self::assertStringContainsString('_is_same_site_request()', $cartPhp);
        self::assertStringContainsString('HTTP_SEC_FETCH_SITE', $cartPhp);
        self::assertStringNotContainsString("create_nonce('kcart_action')", $cartPhp);

        $installPhp = file_get_contents($couchDir . '/install.php');
        self::assertIsString($installPhp);
        self::assertStringNotContainsString('new KAuth()', $installPhp);
        self::assertStringContainsString('PasswordHasher()', $installPhp);

        $functionsPhp = file_get_contents($couchDir . '/functions.php');
        self::assertIsString($functionsPhp);
        self::assertStringContainsString('trim( (string)$val )', $functionsPhp);
    }
}
