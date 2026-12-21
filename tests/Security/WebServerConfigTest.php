<?php

declare(strict_types=1);

namespace CouchCMS\Tests\Security;

use PHPUnit\Framework\TestCase;

/**
 * The web-server configuration shipped with the CMS (.htaccess files, nginx example).
 */
final class WebServerConfigTest extends TestCase
{
    private const array PRIVATE_FOLDERS = ['vendor', 'src', 'tests', 'bin', 'storage', 'content', 'deploy'];

    private const array PRIVATE_FILES = [
        'composer.json',
        'composer.lock',
        'phpunit.xml',
        'phpstan.neon',
        'rector.php',
        '.php-cs-fixer.dist.php',
    ];

    public function testWebServerConfigLeavesTheFramingPolicyToTheApplication(): void
    {
        // Browsers enforce every Content-Security-Policy header they get, and the admin-panel frames
        // its own pages: a second policy from the web-server (as "DENY" / 'none' once was) breaks it.
        foreach (['couch/.htaccess', '.htaccess', 'deploy/nginx-couchcms.conf.example'] as $file) {
            $directives = $this->directives($file);

            self::assertStringNotContainsStringIgnoringCase('X-Frame-Options', $directives, $file);
            self::assertStringNotContainsStringIgnoringCase('frame-ancestors', $directives, $file);
            self::assertStringNotContainsString('DENY"', $directives, $file);
        }

        // the uploads folder sets a policy for static files only, and never a framing one
        $uploads = $this->directives('couch/uploads/.htaccess');
        self::assertStringNotContainsStringIgnoringCase('X-Frame-Options', $uploads);
        self::assertStringNotContainsStringIgnoringCase('frame-ancestors', $uploads);
    }

    public function testRootHtaccessKeepsTheBrowserOutOfNonPublicPaths(): void
    {
        $directives = $this->directives('.htaccess');

        // folders: by mod_rewrite, relative to the folder of the .htaccess
        $rule = '#' . $this->capture('/^\s*RewriteRule\s+(\S+)\s+-\s+\[F[,\]]/m', $directives) . '#i';
        foreach (self::PRIVATE_FOLDERS as $folder) {
            self::assertSame(1, preg_match($rule, $folder . '/x.php'), $folder);
            self::assertSame(1, preg_match($rule, $folder), $folder);
            // (the fallback for servers without mod_rewrite names it too)
            self::assertGreaterThanOrEqual(2, preg_match_all('/\b' . preg_quote($folder, '/') . '\b/', $directives), $folder);
        }
        foreach (['index.php', 'blog/vendor/x.css', 'assets/src/a.js', 'couch/index.php', 'couch/includes/x.js', 'vendors.php', 'contents/a.html', 'binary.php'] as $public) {
            self::assertSame(0, preg_match($rule, $public), $public);
        }

        // files: by name
        $files = '#' . $this->capture('/<FilesMatch\s+"([^"]+)">/', $directives) . '#';
        foreach ([...self::PRIVATE_FILES, '.gitignore', '.env', '.htpasswd', 'news.twig', 'a.b.twig'] as $file) {
            self::assertSame(1, preg_match($files, $file), $file);
        }
        foreach (['index.php', 'about.php', 'rector.html', 'composer.php', 'sitemap.xml', 'robots.txt', 'twig.php', 'news.twig.php', 'twig'] as $public) {
            self::assertSame(0, preg_match($files, $public), $public);
        }

        // both generations of Apache's access control
        self::assertStringContainsString('Require all denied', $directives);
        self::assertStringContainsString('Deny from all', $directives);
        self::assertStringContainsString('<IfModule mod_authz_core.c>', $directives);
        self::assertStringContainsString('<IfModule !mod_authz_core.c>', $directives);
    }

    public function testPrivateFoldersCarryTheirOwnDenyAll(): void
    {
        // vendor/ is created by Composer and cannot ship one: see DirectoryGuardTest
        $folders = [...array_diff(self::PRIVATE_FOLDERS, ['vendor']), 'couch/cache', 'couch/snippets', 'couch/uploads/attachments', 'couch/uploads/file/secure'];

        foreach ($folders as $folder) {
            $directives = $this->directives($folder . '/.htaccess');
            self::assertStringContainsString('Require all denied', $directives, $folder);
            self::assertStringContainsString('Deny from all', $directives, $folder);
            self::assertStringNotContainsString('<Files', $directives, $folder . ': has to cover every file');
        }
    }

    public function testUploadsFolderNeverExecutesAndSandboxesActiveContent(): void
    {
        $directives = $this->directives('couch/uploads/.htaccess');

        // handlers are taken away - an extension list alone misses whatever the server maps besides
        self::assertStringContainsString('SetHandler default-handler', $directives);
        $removed = explode(' ', $this->capture('/^\s*RemoveHandler\s+(.+)$/m', $directives));
        foreach (['.php', '.phtml', '.pht', '.phps', '.phar'] as $ext) {
            self::assertContains($ext, $removed, $ext);
        }
        self::assertSame(1, preg_match('/<IfModule mod_php\.c>\s*php_flag engine off\s*<\/IfModule>/', $directives));
        self::assertStringContainsString('-ExecCGI', $directives);
        self::assertStringContainsString('-Indexes', $directives);

        // script-like files are refused
        $denied = '#' . $this->capture('/<FilesMatch\s+"([^"]+)">\s*<IfModule mod_authz_core\.c>\s*Require all denied/', $directives) . '#';
        foreach (['a.php', 'a.PHP', 'a.php5', 'a.php8', 'a.phps', 'a.pht', 'a.phtml', 'a.PhTmL', 'a.phar', 'a.php_bak', 'a.jpg.php', 'a.cgi', 'a.pl', 'a.py', 'a.sh', 'a.shtml', 'a.swf'] as $name) {
            self::assertSame(1, preg_match($denied, $name), $name);
        }
        foreach (['a.jpg', 'a.png', 'a.pdf', 'a.svg', 'photo.jpeg', 'graph.webp', 'alphabet.txt', 'a.php.jpg', 'my.photos.zip'] as $name) {
            self::assertSame(0, preg_match($denied, $name), $name);
        }

        // SVG is served (existing sites use it) - sandboxed, as is other active content
        $sandboxed = '#' . $this->capture('/<FilesMatch\s+"([^"]+)">\s*Header always set Content-Security-Policy "sandbox"/', $directives) . '#';
        foreach (['logo.svg', 'logo.SVG', 'logo.svgz', 'page.html', 'page.htm', 'feed.xml', 'page.xhtml'] as $name) {
            self::assertSame(1, preg_match($sandboxed, $name), $name);
            self::assertSame(0, preg_match($denied, $name), $name);
        }
        self::assertSame(0, preg_match($sandboxed, 'photo.jpg'));
        self::assertStringContainsString('X-Content-Type-Options "nosniff"', $directives);
    }

    public function testNginxExampleDoesNotDependOnLocationOrder(): void
    {
        $directives = $this->directives('deploy/nginx-couchcms.conf.example');

        // "^~" prefix locations are final: a generic "location ~ \.php$" of the site cannot win
        foreach ([...self::PRIVATE_FOLDERS, 'couch/cache', 'couch/snippets'] as $folder) {
            self::assertMatchesRegularExpression(
                '#^location \^~ /' . preg_quote($folder, '#') . '/\s+\{ deny all; \}$#m',
                $directives,
                $folder,
            );
        }
        foreach ([...self::PRIVATE_FILES, 'couch/config.php'] as $file) {
            self::assertMatchesRegularExpression(
                '#^location = /' . preg_quote($file, '#') . '\s+\{ deny all; \}$#m',
                $directives,
                $file,
            );
        }

        // template sources are not served, wherever the site keeps its snippets
        $data = '#' . $this->capture('#^location ~\* (\S*sqlite\S*)\s+\{ deny all; \}$#m', $directives) . '#i';
        foreach (['/snippets/pages/news.twig', '/x.TWIG', '/content/site.sqlite', '/.env'] as $private) {
            self::assertSame(1, preg_match($data, $private), $private);
        }
        foreach (['/index.php', '/twig.php', '/news.twig.php', '/assets/twig.js'] as $public) {
            self::assertSame(0, preg_match($data, $public), $public);
        }

        // uploads: one final prefix location, static only
        $uploads = $this->capture('#^location \^~ /couch/uploads/ \{\n(.*?)^\}$#ms', $directives);
        self::assertStringNotContainsString('fastcgi_pass', $uploads);
        self::assertStringNotContainsString('proxy_pass', $uploads);
        self::assertStringContainsString('location ^~ /couch/uploads/attachments/ { deny all; }', $uploads);
        self::assertStringContainsString('location ^~ /couch/uploads/file/secure/ { deny all; }', $uploads);
        self::assertStringContainsString('add_header Content-Security-Policy "sandbox" always;', $uploads);

        // nothing is handed to PHP by this file at all
        self::assertStringNotContainsString('fastcgi_pass', $directives);
    }

    /**
     * The first group of a pattern that has to match.
     */
    private function capture(string $pattern, string $subject): string
    {
        $matched = preg_match($pattern, $subject, $m);
        self::assertSame(1, $matched, 'Not found: ' . $pattern);

        return $m[1] ?? '';
    }

    /**
     * A config file without its comments and blank lines.
     */
    private function directives(string $relativeFile): string
    {
        $path = dirname(__DIR__, 2) . '/' . $relativeFile;
        self::assertFileExists($path);

        $lines = file($path, FILE_IGNORE_NEW_LINES);
        self::assertNotFalse($lines);

        $kept = [];
        foreach ($lines as $line) {
            $withoutComment = preg_replace('/(^|\s)#.*$/', '', $line);
            if (trim((string) $withoutComment) !== '') {
                $kept[] = rtrim((string) $withoutComment);
            }
        }

        return implode("\n", $kept) . "\n";
    }
}
