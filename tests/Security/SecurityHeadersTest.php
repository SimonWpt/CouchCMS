<?php

declare(strict_types=1);

namespace CouchCMS\Tests\Security;

use CouchCMS\Security\SecurityHeaders;
use PHPUnit\Framework\TestCase;

final class SecurityHeadersTest extends TestCase
{
    public function testPagesMayBeFramedByTheSiteItselfOnly(): void
    {
        $headers = SecurityHeaders::baseHeaders();

        // The admin-panel shows its own pages in iframes (pickers, popup editing, gallery upload,
        // media browser): 'DENY' / 'none' would break all of those.
        self::assertSame('SAMEORIGIN', $headers['X-Frame-Options']);
        self::assertSame("frame-ancestors 'self'", $headers['Content-Security-Policy']);
        self::assertSame('nosniff', $headers['X-Content-Type-Options']);
        self::assertSame('strict-origin-when-cross-origin', $headers['Referrer-Policy']);
    }

    public function testForcedDownloadIsSandboxedAttachment(): void
    {
        $headers = SecurityHeaders::attachmentHeaders('report.html', 'text/html', 1234);

        self::assertSame('attachment; filename="report.html"', $headers['Content-Disposition']);
        self::assertSame('sandbox', $headers['Content-Security-Policy']);
        self::assertSame('nosniff', $headers['X-Content-Type-Options']);
        self::assertSame('text/html', $headers['Content-Type']);
        self::assertSame('1234', $headers['Content-Length']);
    }

    public function testContentLengthIsOnlySentWhenTheSizeIsKnown(): void
    {
        // a wrong "Content-Length: 0" makes browsers discard the body
        foreach ([null, 0, -1] as $unknown) {
            self::assertArrayNotHasKey('Content-Length', SecurityHeaders::attachmentHeaders('a.pdf', 'application/pdf', $unknown));
            self::assertArrayNotHasKey('Content-Length', SecurityHeaders::inlineFileHeaders('a.pdf', 'application/pdf', $unknown));
        }
        self::assertArrayNotHasKey('Content-Length', SecurityHeaders::attachmentHeaders('a.pdf', 'application/pdf'));
        self::assertSame('7', SecurityHeaders::inlineFileHeaders('a.pdf', 'application/pdf', 7)['Content-Length']);
    }

    public function testFilesThatAreNotForcedDownloadsAreShownInPlace(): void
    {
        $pdf = SecurityHeaders::inlineFileHeaders('contract.pdf', 'application/pdf', 99);
        self::assertSame('inline; filename="contract.pdf"', $pdf['Content-Disposition']);
        self::assertSame('application/pdf', $pdf['Content-Type']);
        self::assertSame('nosniff', $pdf['X-Content-Type-Options']);
        // a sandboxed PDF does not open in the browser's viewer
        self::assertArrayNotHasKey('Content-Security-Policy', $pdf);

        $jpg = SecurityHeaders::inlineFileHeaders('photo.jpg', 'image/jpeg');
        self::assertStringStartsWith('inline;', $jpg['Content-Disposition']);
        self::assertArrayNotHasKey('Content-Security-Policy', $jpg);

        // ... but what could run script in the site's origin is sandboxed, inline or not
        foreach (['text/html', 'TEXT/HTML', 'image/svg+xml', 'application/xhtml+xml', 'text/xml', 'application/javascript'] as $type) {
            $active = SecurityHeaders::inlineFileHeaders('file', $type);
            self::assertSame('sandbox', $active['Content-Security-Policy'] ?? null, $type);
            self::assertSame('nosniff', $active['X-Content-Type-Options'], $type);
        }
    }

    public function testFileNameAndTypeCannotInjectHeaders(): void
    {
        $name = "..\\..\\evil\"name\r\nSet-Cookie: a=b.pdf";
        foreach ([SecurityHeaders::attachmentHeaders($name, "text/plain\r\nX-Evil: 1"), SecurityHeaders::inlineFileHeaders($name, 'text/html; charset=utf-7')] as $headers) {
            foreach ($headers as $value) {
                self::assertStringNotContainsString("\r", $value);
                self::assertStringNotContainsString("\n", $value);
            }
            self::assertSame(2, substr_count($headers['Content-Disposition'], '"'));
            self::assertStringNotContainsString('\\', $headers['Content-Disposition']);
            self::assertSame('application/octet-stream', $headers['Content-Type']);
        }

        self::assertSame('attachment; filename="download"', SecurityHeaders::attachmentHeaders('', 'text/plain')['Content-Disposition']);
        self::assertSame('attachment; filename="passwd"', SecurityHeaders::attachmentHeaders('/etc/passwd', 'text/plain')['Content-Disposition']);
    }

    public function testCacheHeadersHonourTheRequestedLifetime(): void
    {
        $now = 1_700_000_000;

        $cached = SecurityHeaders::fileCacheHeaders(3600, $now);
        self::assertSame('max-age=3600, must-revalidate', $cached['Cache-Control']);
        self::assertSame(gmdate('D, d M Y H:i:s', $now + 3600) . ' GMT', $cached['Expires']);
        self::assertSame('public', $cached['Pragma']);

        foreach ([0, -5] as $none) {
            $uncached = SecurityHeaders::fileCacheHeaders($none, $now);
            self::assertSame('private, must-revalidate', $uncached['Cache-Control']);
            self::assertSame('0', $uncached['Expires']);
        }
        self::assertSame('private, must-revalidate', SecurityHeaders::fileCacheHeaders()['Cache-Control']);
    }
}
