<?php

declare(strict_types=1);

namespace CouchCMS\Security;

final class SecurityHeaders
{
    /**
     * @return array<string, string>
     */
    public static function baseHeaders(): array
    {
        return [
            'X-Frame-Options' => 'DENY',
            'Content-Security-Policy' => "frame-ancestors 'none'",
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

    public static function emitBase(): void
    {
        if (headers_sent()) {
            return;
        }

        foreach (self::baseHeaders() as $name => $value) {
            header($name . ': ' . $value);
        }
    }

    public static function emitAdminNoCache(): void
    {
        if (headers_sent()) {
            return;
        }

        foreach (self::adminNoCacheHeaders() as $name => $value) {
            header($name . ': ' . $value);
        }
    }

    public static function emitAttachmentHeaders(string $filename, string $mimeType, int $size): void
    {
        if (headers_sent()) {
            return;
        }

        $safeFilename = str_replace(['"', "\r", "\n", "\0", '/', '\\'], '', basename($filename));
        if ($safeFilename === '') {
            $safeFilename = 'download';
        }

        header('Content-Security-Policy: sandbox');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store');
        header('Content-Type: ' . $mimeType);
        header('Content-Disposition: attachment; filename="' . $safeFilename . '"');
        header('Content-Length: ' . $size);
    }
}
