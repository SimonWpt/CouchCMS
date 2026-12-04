<?php

declare(strict_types=1);

namespace CouchCMS\Config;

final readonly class AppConfig
{
    /**
     * @param list<string> $allowedHosts
     * @param list<string> $trustedProxies
     */
    public function __construct(
        public string $siteDir,
        public string $couchDir,
        public string $siteUrl,
        public string $adminUrl,
        public string $contentDir,
        public string $templatesDir,
        public string $storageDir,
        public string $sqlitePath,
        public string $uploadsDir,
        public string $uploadsUrl,
        public string $secretKey,
        public array $allowedHosts = [],
        public array $trustedProxies = [],
        public bool $prettyUrls = false,
        public bool $debugMode = false,
    ) {}

    public static function fromEnvironment(
        string $siteDir,
        string $couchDir,
        string $siteUrl,
        string $secretKey,
    ): self {
        $normSiteDir = rtrim(str_replace('\\', '/', $siteDir), '/') . '/';
        $normCouchDir = rtrim(str_replace('\\', '/', $couchDir), '/') . '/';
        $projectRoot = rtrim(dirname(rtrim($normCouchDir, '/')), '/') . '/';
        $normSiteUrl = rtrim($siteUrl, '/') . '/';

        $storageDir = $projectRoot . 'storage/';

        /** @var list<string> $allowedHosts */
        $allowedHosts = defined('K_ALLOWED_HOSTS') && is_array(constant('K_ALLOWED_HOSTS'))
            ? array_values(array_filter(array_map(strval(...), constant('K_ALLOWED_HOSTS')), static fn(string $v): bool => $v !== ''))
            : [];

        /** @var list<string> $trustedProxies */
        $trustedProxies = defined('K_TRUSTED_PROXIES') && is_array(constant('K_TRUSTED_PROXIES'))
            ? array_values(array_filter(array_map(strval(...), constant('K_TRUSTED_PROXIES')), static fn(string $v): bool => $v !== ''))
            : [];

        return new self(
            siteDir: $normSiteDir,
            couchDir: $normCouchDir,
            siteUrl: $normSiteUrl,
            adminUrl: $normSiteUrl . 'couch/',
            contentDir: $projectRoot . 'content/',
            templatesDir: $normSiteDir,
            storageDir: $storageDir,
            sqlitePath: $storageDir . 'database/couch.sqlite',
            uploadsDir: $normCouchDir . 'uploads/',
            uploadsUrl: $normSiteUrl . 'couch/uploads/',
            secretKey: $secretKey,
            allowedHosts: $allowedHosts,
            trustedProxies: $trustedProxies,
            prettyUrls: defined('K_PRETTY_URLS') && (bool) constant('K_PRETTY_URLS'),
            debugMode: defined('K_DEBUG') && (bool) constant('K_DEBUG'),
        );
    }
}
