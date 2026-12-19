<?php

declare(strict_types=1);

namespace CouchCMS\Security;

final class SecurityHeaders
{
    /**
     * Content types a browser would execute or interpret in the site's origin when shown inline.
     *
     * @var list<string>
     */
    private const array ACTIVE_CONTENT_TYPES = [
        'text/html',
        'application/xhtml+xml',
        'image/svg+xml',
        'text/xml',
        'application/xml',
        'text/xsl',
        'application/x-javascript',
        'application/javascript',
        'text/javascript',
        'application/x-shockwave-flash',
    ];

    /**
     * Headers sent with every page the CMS generates (front-end and admin-panel).
     *
     * Framing is limited to the site itself rather than forbidden: the admin-panel shows its own
     * pages in iframes (tile and relation pickers, popup/inline editing from the front-end,
     * gallery upload, media browser).
     *
     * This is the only place that defines the framing policy. The web-server configuration shipped
     * with the CMS deliberately does not repeat it: browsers enforce every Content-Security-Policy
     * header they receive, so a second, different one could only ever break things.
     *
     * @return array<string, string>
     */
    public static function baseHeaders(): array
    {
        return [
            'X-Frame-Options' => 'SAMEORIGIN',
            'Content-Security-Policy' => "frame-ancestors 'self'",
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function adminNoCacheHeaders(): array
    {
        return [
            'Cache-Control' => 'no-store, no-cache, must-revalidate, private',
            'Pragma' => 'no-cache',
            'Expires' => 'Thu, 01 Jan 1970 00:00:00 GMT',
        ];
    }

    /**
     * Headers for a file the browser must save rather than show (forced download).
     * Content-Length is included only when the size is known.
     *
     * @return array<string, string>
     */
    public static function attachmentHeaders(string $filename, string $mimeType, ?int $size = null): array
    {
        $headers = [
            'Content-Security-Policy' => 'sandbox',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Type' => self::safeMimeType($mimeType),
            'Content-Disposition' => 'attachment; filename="' . self::safeFilename($filename) . '"',
        ];

        if ($size !== null && $size > 0) {
            $headers['Content-Length'] = (string) $size;
        }

        return $headers;
    }

    /**
     * Headers for a file the browser may show in place (e.g. a PDF in its viewer, an image).
     *
     * The type is never sniffed, and types that could run script in the site's origin
     * (HTML, SVG, XML ...) are additionally sandboxed.
     * Content-Length is included only when the size is known.
     *
     * @return array<string, string>
     */
    public static function inlineFileHeaders(string $filename, string $mimeType, ?int $size = null): array
    {
        $mimeType = self::safeMimeType($mimeType);

        $headers = [
            'X-Content-Type-Options' => 'nosniff',
            'Content-Type' => $mimeType,
            'Content-Disposition' => 'inline; filename="' . self::safeFilename($filename) . '"',
        ];

        if (in_array(strtolower($mimeType), self::ACTIVE_CONTENT_TYPES, true)) {
            $headers['Content-Security-Policy'] = 'sandbox';
        }

        if ($size !== null && $size > 0) {
            $headers['Content-Length'] = (string) $size;
        }

        return $headers;
    }

    /**
     * Cache headers for a served file: publicly cacheable for $cacheForSeconds if that is positive,
     * otherwise private and always revalidated.
     *
     * @return array<string, string>
     */
    public static function fileCacheHeaders(int $cacheForSeconds = 0, ?int $now = null): array
    {
        if ($cacheForSeconds > 0) {
            return [
                'Pragma' => 'public',
                'Expires' => gmdate('D, d M Y H:i:s', ($now ?? time()) + $cacheForSeconds) . ' GMT',
                'Cache-Control' => 'max-age=' . $cacheForSeconds . ', must-revalidate',
            ];
        }

        return [
            'Pragma' => 'public',
            'Expires' => '0',
            'Cache-Control' => 'private, must-revalidate',
        ];
    }

    public static function emitBase(): void
    {
        self::emit(self::baseHeaders());
    }

    public static function emitAdminNoCache(): void
    {
        self::emit(self::adminNoCacheHeaders());
    }

    /**
     * Sends the headers of a forced download. Pass a null (or non-positive) size if it is not known.
     */
    public static function emitAttachmentHeaders(string $filename, string $mimeType, ?int $size = null): void
    {
        self::emit(self::attachmentHeaders($filename, $mimeType, $size));
    }

    /**
     * Sends the headers of a file shown in place. Pass a null (or non-positive) size if it is not known.
     */
    public static function emitInlineFileHeaders(string $filename, string $mimeType, ?int $size = null): void
    {
        self::emit(self::inlineFileHeaders($filename, $mimeType, $size));
    }

    public static function emitFileCacheHeaders(int $cacheForSeconds = 0): void
    {
        self::emit(self::fileCacheHeaders($cacheForSeconds));
    }

    /**
     * @param array<string, string> $headers
     */
    private static function emit(array $headers): void
    {
        if (headers_sent()) {
            return;
        }

        foreach ($headers as $name => $value) {
            header($name . ': ' . $value);
        }
    }

    private static function safeFilename(string $filename): string
    {
        $safeFilename = str_replace(['"', "\r", "\n", "\0", '/', '\\'], '', basename($filename));

        return $safeFilename === '' ? 'download' : $safeFilename;
    }

    private static function safeMimeType(string $mimeType): string
    {
        $mimeType = trim($mimeType);

        return preg_match('#^[A-Za-z0-9][A-Za-z0-9!\#$&^_.+-]*/[A-Za-z0-9][A-Za-z0-9!\#$&^_.+-]*$#', $mimeType) === 1
            ? $mimeType
            : 'application/octet-stream';
    }
}
