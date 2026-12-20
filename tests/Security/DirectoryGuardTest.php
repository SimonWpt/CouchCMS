<?php

declare(strict_types=1);

namespace CouchCMS\Tests\Security;

use CouchCMS\Security\DirectoryGuard;
use PHPUnit\Framework\TestCase;

final class DirectoryGuardTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/couch_dirguard_' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/vendor', 0o777, true);
    }

    protected function tearDown(): void
    {
        @chmod($this->dir . '/vendor', 0o755);
        @unlink($this->dir . '/vendor/.htaccess');
        @rmdir($this->dir . '/vendor');
        @rmdir($this->dir);
    }

    public function testWritesTheSameRulesAsTheShippedFolders(): void
    {
        self::assertTrue(DirectoryGuard::denyWebAccess($this->dir . '/vendor/'));

        $written = (string) file_get_contents($this->dir . '/vendor/.htaccess');
        self::assertSame(DirectoryGuard::DENY_ALL, $written);
        self::assertSame(file_get_contents(dirname(__DIR__, 2) . '/src/.htaccess'), $written);
        self::assertSame(0o644, fileperms($this->dir . '/vendor/.htaccess') & 0o777);
    }

    public function testKeepsAnExistingDenyingFileButReplacesOneThatDeniesNothing(): void
    {
        $file = $this->dir . '/vendor/.htaccess';

        $custom = "# tightened by the site owner\nRequire all denied\n";
        file_put_contents($file, $custom);
        self::assertTrue(DirectoryGuard::denyWebAccess($this->dir . '/vendor'));
        self::assertSame($custom, file_get_contents($file));

        file_put_contents($file, "Options -Indexes\n");
        self::assertTrue(DirectoryGuard::denyWebAccess($this->dir . '/vendor'));
        self::assertSame(DirectoryGuard::DENY_ALL, file_get_contents($file));
    }

    public function testReportsFoldersItCannotProtect(): void
    {
        self::assertFalse(DirectoryGuard::denyWebAccess(''));
        self::assertFalse(DirectoryGuard::denyWebAccess($this->dir . '/missing'));

        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('root ignores directory permissions');
        }
        chmod($this->dir . '/vendor', 0o555);
        self::assertFalse(DirectoryGuard::denyWebAccess($this->dir . '/vendor'));
        self::assertFileDoesNotExist($this->dir . '/vendor/.htaccess');
    }

    public function testComposerAndBothInstallersProtectTheVendorFolder(): void
    {
        $root = dirname(__DIR__, 2);

        $composer = json_decode((string) file_get_contents($root . '/composer.json'), true, 16, JSON_THROW_ON_ERROR);
        self::assertIsArray($composer);
        self::assertIsArray($composer['scripts'] ?? null);
        self::assertSame('@php bin/protect-vendor.php', $composer['scripts']['post-autoload-dump'] ?? null);
        self::assertFileExists($root . '/bin/protect-vendor.php');

        foreach (['bin/couch', 'couch/install.php'] as $installer) {
            self::assertStringContainsString('DirectoryGuard::denyWebAccess(', (string) file_get_contents($root . '/' . $installer), $installer);
        }
    }
}
