<?php

declare(strict_types=1);

namespace CouchCMS\Security;

use NoDiscard;

final class UrlValidator
{
    #[NoDiscard]
    public function sanitizeUrl(string $url, string $default, string $siteUrl, bool $onlyLocal = false): string
    {
        $url = $this->stripControlAndNewlines(trim($url));
        $default = trim($default);

        if ($url === '') {
            return $default;
        }

        if ($onlyLocal) {
            $fallback = $default !== '' ? $default : $siteUrl;

            return $this->isLocalUrl($url, $siteUrl) ? $url : $fallback;
        }

        $parsed = parse_url($url);
        if ($parsed === false) {
            return $default;
        }

        if (isset($parsed['scheme'])) {
            $scheme = strtolower($parsed['scheme']);
            if (!in_array($scheme, ['http', 'https'], true)) {
                return $default;
            }
        }

        return $url;
    }

    #[NoDiscard]
    public function isLocalUrl(string $url, string $siteUrl): bool
    {
        if ($url === '' || str_contains($url, "\0") || str_contains($url, '\\')) {
            return false;
        }

        // Reject scheme-relative URLs (//evil.example) and relative paths with embedded colons/at-signs masquerading as authority
        if (str_starts_with($url, '/')) {
            return !str_starts_with($url, '//') && !str_starts_with($url, '/\\');
        }

        $parsedTarget = parse_url($url);
        $parsedSite = parse_url($siteUrl);

        if ($parsedTarget === false || $parsedSite === false) {
            return false;
        }

        // Reject userinfo (@) tricks such as http://site.example@evil.example/
        if (isset($parsedTarget['user']) || isset($parsedTarget['pass'])) {
            return false;
        }

        $targetScheme = isset($parsedTarget['scheme']) ? strtolower($parsedTarget['scheme']) : '';
        $siteScheme = isset($parsedSite['scheme']) ? strtolower($parsedSite['scheme']) : '';
        $targetHost = isset($parsedTarget['host']) ? strtolower($parsedTarget['host']) : '';
        $siteHost = isset($parsedSite['host']) ? strtolower($parsedSite['host']) : '';

        if ($targetScheme === '' || $targetHost === '' || $siteScheme === '' || $siteHost === '') {
            return false;
        }

        if (!in_array($targetScheme, ['http', 'https'], true)) {
            return false;
        }

        if ($targetScheme !== $siteScheme || $targetHost !== $siteHost) {
            return false;
        }

        $targetPort = $parsedTarget['port'] ?? null;
        $sitePort = $parsedSite['port'] ?? null;

        return $targetPort === $sitePort;
    }

    /**
     * @param list<string> $allowedHosts
     */
    #[NoDiscard]
    public function resolveAllowedHost(string $rawHost, array $allowedHosts, string $fallbackHost): string
    {
        $candidate = strtolower(trim($rawHost));
        if ($candidate === '' || str_contains($candidate, '@') || str_contains($candidate, '/') || str_contains($candidate, '\\')) {
            return $fallbackHost;
        }

        // Strict host[:port] syntax check
        if (preg_match('/^[a-z0-9.\-]+(?::\d{1,5})?$/', $candidate) !== 1) {
            return $fallbackHost;
        }

        if ($allowedHosts === []) {
            return $fallbackHost;
        }

        $normalizedAllowed = array_map(static fn(string $h): string => strtolower(trim($h)), $allowedHosts);

        return in_array($candidate, $normalizedAllowed, true) ? $candidate : $fallbackHost;
    }

    private function stripControlAndNewlines(string $url): string
    {
        $url = preg_replace('/[\x00-\x1F\x7F<>"]/', '', $url) ?? '';

        do {
            $previous = $url;
            $url = str_ireplace(['%0d', '%0a', '%00'], '', $url);
        } while ($url !== $previous);

        return $url;
    }
}
