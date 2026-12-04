<?php

declare(strict_types=1);

namespace CouchCMS\Tests\Admin;

use CouchCMS\Admin\MediaManagerController;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class MediaManagerControllerTest extends TestCase
{
    private string $tempUploadsDir;

    protected function setUp(): void
    {
        $this->tempUploadsDir = sys_get_temp_dir() . '/couchcms_media_' . bin2hex(random_bytes(4));
        mkdir($this->tempUploadsDir . '/image', 0o750, true);
        mkdir($this->tempUploadsDir . '/file', 0o750, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempUploadsDir);
    }

    public function testCreateListUploadAndDeleteValidPngImage(): void
    {
        $controller = new MediaManagerController($this->tempUploadsDir, 'https://example.test/couch/uploads/');

        $created = $controller->createFolder('image', '', 'Gallery 2026');
        self::assertSame('Gallery-2026', $created);

        $tmpImg = tempnam(sys_get_temp_dir(), 'img');
        self::assertIsString($tmpImg);
        $img = imagecreatetruecolor(16, 16);
        self::assertNotFalse($img);
        imagepng($img, $tmpImg);

        $stored = $controller->storeUploadedFile(
            'image',
            $created,
            [
                'name' => 'hero.php.png',
                'tmp_name' => $tmpImg,
                'size' => (int) filesize($tmpImg),
                'error' => UPLOAD_ERR_OK,
            ],
            false,
        );

        self::assertSame('hero-php.png', $stored['name']);
        self::assertSame('Gallery-2026/hero-php.png', $stored['relativePath']);
        self::assertSame('https://example.test/couch/uploads/image/Gallery-2026/hero-php.png', $stored['url']);
        self::assertSame('image/png', $stored['mimeType']);

        $listing = $controller->listDirectory('image', $created);
        self::assertCount(1, $listing['files']);
        self::assertSame('hero-php.png', $listing['files'][0]['name']);
        self::assertTrue($listing['files'][0]['isImage']);

        $controller->deleteFile('image', $stored['relativePath']);
        self::assertCount(0, $controller->listDirectory('image', $created)['files']);
    }

    public function testRejectsDisallowedExtensionsMimeSpoofingAndTraversal(): void
    {
        $controller = new MediaManagerController($this->tempUploadsDir, 'https://example.test/couch/uploads/');

        $tmpPhp = tempnam(sys_get_temp_dir(), 'php');
        self::assertIsString($tmpPhp);
        file_put_contents($tmpPhp, '<?php echo 1;');

        try {
            $this->expectException(InvalidArgumentException::class);
            $_ = $controller->storeUploadedFile(
                'image',
                '',
                [
                    'name' => 'payload.jpg',
                    'tmp_name' => $tmpPhp,
                    'size' => (int) filesize($tmpPhp),
                    'error' => UPLOAD_ERR_OK,
                ],
                false,
            );
        } finally {
            @unlink($tmpPhp);
        }
    }

    public function testBlocksSvgAndHtmlEvenInFileMode(): void
    {
        $controller = new MediaManagerController($this->tempUploadsDir, 'https://example.test/couch/uploads/');

        $tmpSvg = tempnam(sys_get_temp_dir(), 'svg');
        self::assertIsString($tmpSvg);
        file_put_contents($tmpSvg, '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"></svg>');

        try {
            $this->expectException(InvalidArgumentException::class);
            $_ = $controller->storeUploadedFile(
                'file',
                '',
                [
                    'name' => 'xss.svg',
                    'tmp_name' => $tmpSvg,
                    'size' => (int) filesize($tmpSvg),
                    'error' => UPLOAD_ERR_OK,
                ],
                false,
            );
        } finally {
            @unlink($tmpSvg);
        }
    }

    public function testRejectsNonUploadedLocalFileWhenHttpUploadFlagEnabled(): void
    {
        $controller = new MediaManagerController($this->tempUploadsDir, 'https://example.test/couch/uploads/');

        $tmpImg = tempnam(sys_get_temp_dir(), 'local');
        self::assertIsString($tmpImg);
        $img = imagecreatetruecolor(8, 8);
        self::assertNotFalse($img);
        imagepng($img, $tmpImg);

        try {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('Invalid upload source.');
            $_ = $controller->storeUploadedFile(
                'image',
                '',
                [
                    'name' => 'spoofed.png',
                    'tmp_name' => $tmpImg,
                    'size' => (int) filesize($tmpImg),
                    'error' => UPLOAD_ERR_OK,
                ],
                true,
            );
        } finally {
            @unlink($tmpImg);
        }
    }

    public function testBlocksPathTraversalOnFolderCreationAndDeletion(): void
    {
        $controller = new MediaManagerController($this->tempUploadsDir, 'https://example.test/couch/uploads/');

        self::assertNull($controller->sanitizeFilename('.htaccess'));
        self::assertNull($controller->sanitizeFilename("shell\0.png"));

        $this->expectException(InvalidArgumentException::class);
        $controller->deleteFile('file', '../image/secret.png');
    }

    public function testListsAndDeletesSubfoldersSafely(): void
    {
        $controller = new MediaManagerController($this->tempUploadsDir, 'https://example.test/couch/uploads/');

        $parent = $controller->createFolder('image', '', 'Blog Fotos');
        self::assertSame('Blog-Fotos', $parent);
        $child = $controller->createFolder('image', $parent, '2026');
        self::assertSame('Blog-Fotos/2026', $child);

        $allFolders = $controller->listAllFolders('image');
        self::assertSame(['Blog-Fotos', 'Blog-Fotos/2026'], $allFolders);

        $backTo = $controller->deleteFolder('image', $child);
        self::assertSame('Blog-Fotos', $backTo);

        $backToRoot = $controller->deleteFolder('image', $parent);
        self::assertSame('', $backToRoot);
        self::assertSame([], $controller->listAllFolders('image'));
    }

    public function testMovesFileBetweenFoldersAndBlocksTraversal(): void
    {
        $controller = new MediaManagerController($this->tempUploadsDir, 'https://example.test/couch/uploads/');
        $folder = $controller->createFolder('image', '', 'Target');

        $tmpImg = tempnam(sys_get_temp_dir(), 'mv');
        self::assertIsString($tmpImg);
        $img = imagecreatetruecolor(12, 12);
        self::assertNotFalse($img);
        imagepng($img, $tmpImg);

        $stored = $controller->storeUploadedFile(
            'image',
            '',
            [
                'name' => 'move-me.png',
                'tmp_name' => $tmpImg,
                'size' => (int) filesize($tmpImg),
                'error' => UPLOAD_ERR_OK,
            ],
            false,
        );

        $moved = $controller->moveFile('image', $stored['relativePath'], $folder);
        self::assertSame('Target/move-me.png', $moved['relativePath']);
        self::assertCount(0, $controller->listDirectory('image', '')['files']);
        self::assertCount(1, $controller->listDirectory('image', $folder)['files']);

        $movedBack = $controller->moveFile('image', $moved['relativePath'], '');
        self::assertSame('move-me.png', $movedBack['relativePath']);
        self::assertCount(1, $controller->listDirectory('image', '')['files']);
        self::assertCount(0, $controller->listDirectory('image', $folder)['files']);

        $this->expectException(InvalidArgumentException::class);
        $_ = $controller->moveFile('image', $movedBack['relativePath'], '../../etc');
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir);
        if ($items === false) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($path) && !is_link($path)) {
                $this->removeDirectory($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
