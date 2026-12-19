<?php

declare(strict_types=1);

namespace CouchCMS\Tests\Security;

use CouchCMS\Security\CryptoService;
use CouchCMS\Security\HtmlSanitizer;
use CouchCMS\Security\PasswordHasher;
use CouchCMS\Security\PathGuard;
use CouchCMS\Security\SecurityHeaders;
use CouchCMS\Security\UrlValidator;
use PHPUnit\Framework\TestCase;

final class SecurityPrimitivesTest extends TestCase
{
    public function testPasswordHasherUsesArgon2idAndSupportsLegacyRehash(): void
    {
        $hasher = new PasswordHasher();
        $argonHash = $hasher->hash('S3cure!Pass#2026');

        self::assertStringStartsWith('$argon2id$', $argonHash);
        self::assertTrue($hasher->verify('S3cure!Pass#2026', $argonHash));
        self::assertFalse($hasher->verify('wrong', $argonHash));
        self::assertFalse($hasher->needsRehash($argonHash));

        $legacyHash = '$P$B1234567890abcdef';
        self::assertTrue($hasher->needsRehash($legacyHash));
        self::assertTrue($hasher->verify(
            'legacy-pass',
            $legacyHash,
            static fn(string $pw, string $h): bool => $pw === 'legacy-pass' && $h === $legacyHash,
        ));
        self::assertFalse($hasher->verify('legacy-pass', $legacyHash));
    }

    public function testCryptoServiceEncryptsDecryptsAndVerifiesHmac(): void
    {
        $crypto = new CryptoService();
        $secret = $crypto->generateRandomKey(64);
        self::assertSame(64, strlen($secret));

        $token = $crypto->encrypt('couch/uploads/file/secret.pdf', $secret);
        self::assertNotSame('couch/uploads/file/secret.pdf', $token);
        self::assertSame('couch/uploads/file/secret.pdf', $crypto->decrypt($token, $secret));
        self::assertNull($crypto->decrypt($token . 'tampered', $secret));
        self::assertNull($crypto->decrypt($token, 'wrong-secret'));

        $mac = $crypto->hmacSha256('payload', $secret);
        self::assertSame(64, strlen($mac));
        self::assertTrue($crypto->verifyHmac($mac, $mac));
        self::assertFalse($crypto->verifyHmac($mac, '0'));
    }

    public function testPathGuardBlocksTraversalNullBytesAndEscapes(): void
    {
        $baseDir = sys_get_temp_dir() . '/couchcms_pathguard_' . bin2hex(random_bytes(4));
        mkdir($baseDir . '/snippets', 0750, true);
        file_put_contents($baseDir . '/snippets/header.html', '<h1>Hi</h1>');
        file_put_contents($baseDir . '/secret.php', '<?php secret();');

        $guard = new PathGuard();

        try {
            $valid = $guard->confine($baseDir . '/snippets', 'header.html', true);
            self::assertNotNull($valid);
            self::assertStringEndsWith('/snippets/header.html', $valid);

            self::assertNull($guard->confine($baseDir . '/snippets', '../secret.php', true));
            self::assertNull($guard->confine($baseDir . '/snippets', "/etc/passwd\0.html", false));
            self::assertNull($guard->confine($baseDir . '/snippets', '/etc/passwd', false));
            self::assertNull($guard->confine($baseDir . '/snippets', '..\\secret.php', false));

            $nonExistingInside = $guard->confine($baseDir . '/snippets', 'new_file.html', false);
            self::assertNotNull($nonExistingInside);
            self::assertStringEndsWith('/snippets/new_file.html', $nonExistingInside);
        } finally {
            @unlink($baseDir . '/snippets/header.html');
            @unlink($baseDir . '/secret.php');
            @rmdir($baseDir . '/snippets');
            @rmdir($baseDir);
        }
    }

    public function testUrlValidatorBlocksUserinfoDotSuffixAndProtocolRelativeOpenRedirects(): void
    {
        $validator = new UrlValidator();
        $siteUrl = 'https://shop.example.com/';

        self::assertSame('/cart.php', $validator->sanitizeUrl('/cart.php', $siteUrl, $siteUrl, true));
        self::assertSame('https://shop.example.com/checkout', $validator->sanitizeUrl('https://shop.example.com/checkout', $siteUrl, $siteUrl, true));

        // Open redirect tricks must all fall back to $siteUrl
        self::assertSame($siteUrl, $validator->sanitizeUrl('https://shop.example.com@evil.example/phish', $siteUrl, $siteUrl, true));
        self::assertSame($siteUrl, $validator->sanitizeUrl('https://shop.example.com.evil.example/phish', $siteUrl, $siteUrl, true));
        self::assertSame($siteUrl, $validator->sanitizeUrl('//evil.example/phish', $siteUrl, $siteUrl, true));
        self::assertSame($siteUrl, $validator->sanitizeUrl('/\evil.example/phish', $siteUrl, $siteUrl, true));
        self::assertSame($siteUrl, $validator->sanitizeUrl('javascript:alert(1)', $siteUrl, $siteUrl, false));

        // Host allowlist check
        self::assertSame('couchcms.ddev.site', $validator->resolveAllowedHost('COUCHCMS.DDEV.SITE', ['couchcms.ddev.site'], 'localhost'));
        self::assertSame('localhost', $validator->resolveAllowedHost('evil.example', ['couchcms.ddev.site'], 'localhost'));
        self::assertSame('localhost', $validator->resolveAllowedHost('couchcms.ddev.site@evil.example', ['couchcms.ddev.site'], 'localhost'));
    }

    public function testHtmlSanitizerStripsScriptsAndModernEventHandlers(): void
    {
        $sanitizer = new HtmlSanitizer();

        $dirty = '<p onclick="alert(1)" onbeforetoggle="alert(2)">Hello</p><script>alert(3)</script><svg onload="alert(4)"></svg><a href="javascript:alert(5)">Link</a>';
        $clean = $sanitizer->sanitize($dirty);

        self::assertStringContainsString('<p>Hello</p>', $clean);
        self::assertStringNotContainsString('<script', $clean);
        self::assertStringNotContainsString('onclick', $clean);
        self::assertStringNotContainsString('onbeforetoggle', $clean);
        self::assertStringNotContainsString('<svg', $clean);
        self::assertStringNotContainsString('javascript:', $clean);
    }

    public function testSecurityHeadersIncludeAntiClickjackingAndAdminNoStore(): void
    {
        $base = SecurityHeaders::baseHeaders();
        // same-origin framing: the admin-panel shows its own pages in iframes
        self::assertSame('SAMEORIGIN', $base['X-Frame-Options']);
        self::assertSame("frame-ancestors 'self'", $base['Content-Security-Policy']);
        self::assertSame('nosniff', $base['X-Content-Type-Options']);

        $admin = SecurityHeaders::adminNoCacheHeaders();
        self::assertStringContainsString('no-store', $admin['Cache-Control']);
        self::assertStringContainsString('private', $admin['Cache-Control']);
    }
}
