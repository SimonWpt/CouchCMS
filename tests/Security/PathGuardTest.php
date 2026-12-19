<?php

declare(strict_types=1);

namespace CouchCMS\Tests\Security;

use CouchCMS\Security\PathGuard;
use PHPUnit\Framework\TestCase;

final class PathGuardTest extends TestCase
{
    private string $root;

    private string $base;

    private PathGuard $guard;

    protected function setUp(): void
    {
        $root = realpath(sys_get_temp_dir());
        self::assertIsString($root);

        $this->root = $root . '/couchcms_guard_' . bin2hex(random_bytes(4));
        $this->base = $this->root . '/uploads';
        $this->guard = new PathGuard();

        mkdir($this->base . '/image/sub', 0o750, true);
        file_put_contents($this->base . '/image/pic.png', 'inside');
        file_put_contents($this->root . '/secret.txt', 'outside');
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
    }

    public function testSiblingDirectorySharingThePrefixIsOutside(): void
    {
        // "/…/uploads-evil" begins with the string "/…/uploads" and is still a different directory
        mkdir($this->root . '/uploads-evil');
        file_put_contents($this->root . '/uploads-evil/pic.png', 'evil');
        mkdir($this->root . '/uploads2');

        self::assertSame($this->base . '/image/pic.png', $this->guard->confine($this->base, 'image/pic.png', true));

        foreach (['../uploads-evil/pic.png', '../uploads-evil', '../uploads2/new.png'] as $path) {
            self::assertNull($this->guard->confine($this->base, $path, true), $path);
            self::assertNull($this->guard->confine($this->base, $path, false), $path);
            self::assertFalse($this->guard->isContained($this->base, $path), $path);
        }

        // reached through a symlink, the sibling is refused just the same
        if (@symlink($this->root . '/uploads-evil', $this->base . '/evil')) {
            self::assertNull($this->guard->confine($this->base, 'evil/pic.png', true));
            self::assertNull($this->guard->confine($this->base, 'evil/new.png', false));
            self::assertFalse($this->guard->isContained($this->base, 'evil/pic.png'));
            self::assertFalse($this->guard->isContained($this->base, 'evil/new.png'));
        }

        // a base given with a trailing slash means the same directory
        self::assertSame($this->base . '/image/pic.png', $this->guard->confine($this->base . '/', 'image/pic.png', true));
        self::assertNull($this->guard->confine($this->base . '/', '../uploads-evil/pic.png', true));
    }

    public function testSymlinksLeadingOutOfTheBaseAreRefused(): void
    {
        mkdir($this->root . '/outside');
        file_put_contents($this->root . '/outside/data.txt', 'outside');

        $links = [
            'file-link.txt' => $this->root . '/secret.txt',
            'dir-link' => $this->root . '/outside',
            'image/sub/up' => $this->root,
            'dangling' => $this->root . '/does-not-exist',
        ];
        foreach ($links as $link => $target) {
            if (!@symlink($target, $this->base . '/' . $link)) {
                self::markTestSkipped('Symlinks are not permitted on this filesystem.');
            }
        }
        // a link that stays inside is fine
        self::assertTrue(symlink($this->base . '/image/pic.png', $this->base . '/inner-link.png'));

        $escaping = [
            'file-link.txt',
            'dir-link',
            'dir-link/data.txt',
            'image/sub/up/secret.txt',
            'image/sub/up/outside/data.txt',
        ];
        foreach ($escaping as $path) {
            self::assertNull($this->guard->confine($this->base, $path, true), $path);
            self::assertNull($this->guard->confine($this->base, $path, false), $path);
            self::assertFalse($this->guard->isContained($this->base, $path), $path);
        }

        // not yet existing targets behind an escaping link (what a write would create)
        foreach (['dir-link/new.txt', 'image/sub/up/new.txt', 'dangling', 'dangling/new.txt'] as $path) {
            self::assertNull($this->guard->confine($this->base, $path, false), $path);
            self::assertFalse($this->guard->isContained($this->base, $path), $path);
        }

        self::assertSame($this->base . '/image/pic.png', $this->guard->confine($this->base, 'inner-link.png', true));
        self::assertTrue($this->guard->isContained($this->base, 'inner-link.png'));

        self::assertSame('outside', file_get_contents($this->root . '/secret.txt'));
    }

    public function testPercentEncodedNamesResolveToTheFileTheyStandFor(): void
    {
        // field values and URLs carry folder and file names percent-encoded
        mkdir($this->base . '/image/my folder/Über uns', 0o750, true);
        file_put_contents($this->base . '/image/my folder/Über uns/altes bild.png', 'x');

        $real = $this->base . '/image/my folder/Über uns/altes bild.png';
        self::assertSame($real, $this->guard->confine($this->base, 'image/my folder/Über uns/altes bild.png', true));
        self::assertSame($real, $this->guard->confine($this->base, 'image/my%20folder/%C3%9Cber%20uns/altes%20bild.png', true));
        self::assertTrue($this->guard->isContained($this->base, 'image/my%20folder/%C3%9Cber%20uns/altes%20bild.png'));

        // a name that really contains a percent sequence wins over its decoded reading
        file_put_contents($this->base . '/image/100%25.png', 'literal');
        file_put_contents($this->base . '/image/100%.png', 'decoded');
        self::assertSame($this->base . '/image/100%25.png', $this->guard->confine($this->base, 'image/100%25.png', true));
        self::assertSame($this->base . '/image/100%.png', $this->guard->confine($this->base, 'image/100%.png', true));

        // encoding is no way around the checks
        $attempts = [
            '%2e%2e/secret.txt',
            '..%2Fsecret.txt',
            '%2E%2E%2Fsecret.txt',
            'image/%2e%2e/%2e%2e/secret.txt',
            'image%2F..%2F..%2Fsecret.txt',
            '..%5Csecret.txt',
            '%2Fetc%2Fpasswd',
            'image/pic.png%00.txt',
        ];
        foreach ($attempts as $path) {
            self::assertNull($this->guard->confine($this->base, $path, true), $path);
            self::assertNull($this->guard->confine($this->base, $path, false), $path);
            self::assertFalse($this->guard->isContained($this->base, $path), $path);
        }

        // doubly encoded: never decoded into a traversal by confine(), refused outright by isContained()
        self::assertNull($this->guard->confine($this->base, '%252e%252e/secret.txt', true));
        self::assertFalse($this->guard->isContained($this->base, '%252e%252e/secret.txt'));
        self::assertFalse($this->guard->isContained($this->base, '%25252e%25252e%252Fsecret.txt'));
    }

    public function testIsContainedJudgesPathsThatDoNotExist(): void
    {
        // a value pointing at a file that is gone (or not uploaded yet) is still a path inside
        self::assertTrue($this->guard->isContained($this->base, 'image/gone.png'));
        self::assertTrue($this->guard->isContained($this->base, 'image/no/such/folder/gone.png'));
        self::assertTrue($this->guard->isContained($this->base, 'image/my%20folder/gone.png'));
        self::assertTrue($this->guard->isContained($this->base, 'image/pic.png'));
        self::assertFalse($this->guard->isContained($this->base, ''));

        // ... where confine() insists on existence
        self::assertNull($this->guard->confine($this->base, 'image/gone.png', true));
        self::assertSame($this->base . '/image/gone.png', $this->guard->confine($this->base, 'image/gone.png', false));

        // the uploads directory itself may not exist yet (fresh installation)
        $missingBase = $this->root . '/not-created-yet';
        self::assertTrue($this->guard->isContained($missingBase, 'image/pic.png'));
        self::assertFalse($this->guard->isContained($missingBase, '../secret.txt'));
        self::assertFalse($this->guard->isContained($missingBase, 'image/../../secret.txt'));
        self::assertNull($this->guard->confine($missingBase, 'image/pic.png', true));

        foreach (['../secret.txt', 'image/../../secret.txt', '..', '/etc/passwd', 'C:/Windows/win.ini', "image/pic.png\0", '..\\secret.txt'] as $path) {
            self::assertFalse($this->guard->isContained($this->base, $path), $path);
        }
    }

    private function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);

            return;
        }
        if (!is_dir($path)) {
            return;
        }

        $items = scandir($path);
        foreach ($items === false ? [] : $items as $item) {
            if ($item !== '.' && $item !== '..') {
                $this->remove($path . '/' . $item);
            }
        }
        @rmdir($path);
    }
}
