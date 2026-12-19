<?php

declare(strict_types=1);

namespace CouchCMS\Tests\Admin;

use CouchCMS\Admin\MediaManagerController;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

final class MediaManagerControllerTest extends TestCase
{
    private const string BASE_URL = 'https://example.test/couch/uploads/';

    /** Parent of everything a test creates (removed afterwards). */
    private string $sandboxDir;

    private string $tempUploadsDir;

    /** A directory next to the uploads root: nothing in it may ever be touched. */
    private string $outsideDir;

    protected function setUp(): void
    {
        $this->sandboxDir = sys_get_temp_dir() . '/couchcms_media_' . bin2hex(random_bytes(4));
        $this->tempUploadsDir = $this->sandboxDir . '/uploads';
        $this->outsideDir = $this->sandboxDir . '/outside';
        mkdir($this->tempUploadsDir . '/image', 0o750, true);
        mkdir($this->tempUploadsDir . '/file', 0o750, true);
        mkdir($this->outsideDir, 0o750, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->sandboxDir);
    }

    public function testCreateListUploadAndDeleteValidPngImage(): void
    {
        $controller = $this->controller();

        $created = $controller->createFolder('image', '', 'Gallery 2026');
        self::assertSame('Gallery-2026', $created);

        $stored = $controller->storeUploadedFile('image', $created, $this->upload('hero.php.png', $this->pngFile()), false);

        self::assertSame('hero-php.png', $stored['name']);
        self::assertSame('Gallery-2026/hero-php.png', $stored['relativePath']);
        self::assertSame('https://example.test/couch/uploads/image/Gallery-2026/hero-php.png', $stored['url']);
        self::assertSame('image/png', $stored['mimeType']);

        $listing = $controller->listDirectory('image', $created);
        self::assertSame('Gallery-2026', $listing['folder']);
        self::assertCount(1, $listing['files']);
        self::assertSame('hero-php.png', $listing['files'][0]['name']);
        self::assertTrue($listing['files'][0]['isImage']);
        self::assertTrue($listing['files'][0]['selectable']);

        $controller->deleteFile('image', $stored['relativePath']);
        self::assertCount(0, $controller->listDirectory('image', $created)['files']);
        self::assertFileDoesNotExist($this->tempUploadsDir . '/image/Gallery-2026/hero-php.png');
    }

    public function testRejectsScriptContentDisguisedAsImage(): void
    {
        $controller = $this->controller();
        $tmpPhp = $this->tempFile('<?php echo 1;');

        $message = $this->failureOf(
            fn(): array => $controller->storeUploadedFile('image', '', $this->upload('payload.jpg', $tmpPhp), false),
        );

        self::assertSame('Detected MIME type does not match allowed file type.', $message);
        self::assertSame([], $this->filesBelow($this->tempUploadsDir));
    }

    public function testRejectsDisallowedExtensionsWhateverTheContent(): void
    {
        $controller = $this->controller();

        foreach (['shell.php', 'shell.phtml', 'shell.phar', 'page.html', 'vector.svg', 'archive.exe'] as $name) {
            foreach (['image', 'file'] as $type) {
                // a perfectly valid image as content: it is the name that must be refused
                $message = $this->failureOf(
                    fn(): array => $controller->storeUploadedFile($type, '', $this->upload($name, $this->pngFile()), false),
                );
                self::assertSame('File extension is not permitted.', $message, $type . ': ' . $name);
            }
        }

        // an extension that is fine for files is still not an image
        $message = $this->failureOf(
            fn(): array => $controller->storeUploadedFile('image', '', $this->upload('doc.pdf', $this->pdfFile()), false),
        );
        self::assertSame('File extension is not permitted.', $message);

        // hidden and extension-less names are no file names at all
        foreach (['.htaccess', '.user.ini', 'noextension', ''] as $name) {
            $message = $this->failureOf(
                fn(): array => $controller->storeUploadedFile('file', '', $this->upload($name, $this->pdfFile()), false),
            );
            self::assertSame('Invalid filename.', $message, $name);
        }

        self::assertSame([], $this->filesBelow($this->tempUploadsDir));
    }

    public function testUploadIntoUnresolvableFolderIsAnErrorAndStoresNothing(): void
    {
        $controller = $this->controller();
        $outsideName = basename($this->outsideDir);

        $folders = [
            'does-not-exist',
            '..',
            '../file',
            '../../' . $outsideName,
            '..%2F..%2F' . $outsideName,
            '/etc',
            $this->outsideDir,
            "image\0",
        ];

        foreach ($folders as $folder) {
            $message = $this->failureOf(
                fn(): array => $controller->storeUploadedFile('image', $folder, $this->upload('pic.png', $this->pngFile()), false),
            );
            self::assertSame('Destination folder does not exist.', $message, $folder);
        }

        // neither silently stored in the root of the type, nor anywhere else
        self::assertSame([], $this->filesBelow($this->tempUploadsDir));
        self::assertSame([], $this->filesBelow($this->outsideDir));
    }

    public function testBlocksSvgAndHtmlEvenInFileMode(): void
    {
        $controller = $this->controller();
        $tmpSvg = $this->tempFile('<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"></svg>');

        $message = $this->failureOf(
            fn(): array => $controller->storeUploadedFile('file', '', $this->upload('xss.svg', $tmpSvg), false),
        );
        self::assertSame('File extension is not permitted.', $message);

        // the same content under a permitted extension does not get through either
        $message = $this->failureOf(
            fn(): array => $controller->storeUploadedFile('file', '', $this->upload('xss.png', $tmpSvg), false),
        );
        self::assertSame('Detected MIME type does not match allowed file type.', $message);

        self::assertSame([], $this->filesBelow($this->tempUploadsDir));
    }

    public function testRejectsNonUploadedLocalFileWhenHttpUploadFlagEnabled(): void
    {
        $controller = $this->controller();
        $tmpImg = $this->pngFile();

        $message = $this->failureOf(
            fn(): array => $controller->storeUploadedFile('image', '', $this->upload('spoofed.png', $tmpImg), true),
        );

        self::assertSame('Invalid upload source.', $message);
        self::assertFileExists($tmpImg);
        self::assertSame([], $this->filesBelow($this->tempUploadsDir));
    }

    public function testDeleteCannotReachFilesOutsideTheTypeRoot(): void
    {
        $controller = $this->controller();
        $outsideName = basename($this->outsideDir);

        // real files in the places a traversal would aim at
        $sibling = $this->tempUploadsDir . '/image/secret.png';
        $outside = $this->outsideDir . '/secret.png';
        copy($this->pngFile(), $sibling);
        copy($this->pngFile(), $outside);

        $attempts = [
            '../image/secret.png',
            '..\\image\\secret.png',
            '..%2Fimage%2Fsecret.png',
            '%2e%2e/image/secret.png',
            '../../' . $outsideName . '/secret.png',
            '..%2F..%2F' . $outsideName . '%2Fsecret.png',
            $sibling,
            $outside,
            "../image/secret.png\0.png",
            '',
            '.',
        ];

        foreach ($attempts as $attempt) {
            $message = $this->failureOf(static function () use ($controller, $attempt): void {
                $controller->deleteFile('file', $attempt);
            });
            self::assertSame('Target file does not exist.', $message, $attempt);
            self::assertFileExists($sibling, 'deleted through: ' . $attempt);
            self::assertFileExists($outside, 'deleted through: ' . $attempt);
        }

        // the guard is not just refusing everything: the legitimate path works
        $controller->deleteFile('image', 'secret.png');
        self::assertFileDoesNotExist($sibling);
        self::assertFileExists($outside);
    }

    public function testDeleteAndMoveDoNotFollowSymlinksOutOfTheRoot(): void
    {
        $controller = $this->controller();

        $outsideFile = $this->outsideDir . '/secret.png';
        copy($this->pngFile(), $outsideFile);

        $fileLink = $this->tempUploadsDir . '/image/link.png';
        $dirLink = $this->tempUploadsDir . '/image/linked';
        if (!@symlink($outsideFile, $fileLink) || !@symlink($this->outsideDir, $dirLink)) {
            self::markTestSkipped('Symlinks are not permitted on this filesystem.');
        }
        $folder = $controller->createFolder('image', '', 'Target');

        foreach (['link.png', 'linked/secret.png'] as $path) {
            self::assertSame('Target file does not exist.', $this->failureOf(static function () use ($controller, $path): void {
                $controller->deleteFile('image', $path);
            }));
            self::assertSame('Source file does not exist.', $this->failureOf(
                static fn(): array => $controller->moveFile('image', $path, $folder),
            ));
        }

        // a symlinked folder is no destination either - neither for a move nor for an upload
        $inside = $controller->storeUploadedFile('image', '', $this->upload('inside.png', $this->pngFile()), false);
        self::assertSame('Destination folder does not exist.', $this->failureOf(
            static fn(): array => $controller->moveFile('image', $inside['relativePath'], 'linked'),
        ));
        self::assertSame('Destination folder does not exist.', $this->failureOf(
            fn(): array => $controller->storeUploadedFile('image', 'linked', $this->upload('x.png', $this->pngFile()), false),
        ));

        self::assertFileExists($outsideFile);
        self::assertTrue(is_link($fileLink));
        self::assertSame(['secret.png'], $this->filesBelow($this->outsideDir));
        self::assertFileExists($this->tempUploadsDir . '/image/inside.png');

        // symlinks are not offered by the listing
        $listing = $controller->listDirectory('image', '');
        self::assertSame(['Target'], $listing['folders']);
        self::assertSame(['inside.png'], array_column($listing['files'], 'name'));
    }

    public function testListsAndDeletesSubfoldersSafely(): void
    {
        $controller = $this->controller();

        $parent = $controller->createFolder('image', '', 'Blog Fotos');
        self::assertSame('Blog-Fotos', $parent);
        $child = $controller->createFolder('image', $parent, '2026');
        self::assertSame('Blog-Fotos/2026', $child);

        $allFolders = $controller->listAllFolders('image');
        self::assertSame(['Blog-Fotos', 'Blog-Fotos/2026'], $allFolders);

        // not empty yet
        self::assertSame('Folder must be empty before deleting.', $this->failureOf(
            static fn(): string => $controller->deleteFolder('image', $parent),
        ));
        self::assertDirectoryExists($this->tempUploadsDir . '/image/Blog-Fotos/2026');

        $backTo = $controller->deleteFolder('image', $child);
        self::assertSame('Blog-Fotos', $backTo);

        $backToRoot = $controller->deleteFolder('image', $parent);
        self::assertSame('', $backToRoot);
        self::assertSame([], $controller->listAllFolders('image'));
    }

    public function testFolderCreationAndDeletionStayInsideTheTypeRoot(): void
    {
        $controller = $this->controller();
        $outsideName = basename($this->outsideDir);

        // the name of a new folder is a single clean segment, whatever is submitted
        self::assertSame('a-.-.-etc', $controller->createFolder('image', '', 'a/../../etc'));
        self::assertSame(['a-.-.-etc'], $this->entriesOf($this->tempUploadsDir . '/image'));
        self::assertSame('Ueber-uns', $controller->createFolder('image', '', 'Über uns'));
        self::assertDirectoryDoesNotExist($this->sandboxDir . '/etc');
        self::assertDirectoryDoesNotExist($this->tempUploadsDir . '/etc');

        foreach (['', '.', '..', '../../etc', '.hidden', '.htaccess', "a\0b", '///'] as $name) {
            self::assertSame('Invalid folder name.', $this->failureOf(
                static fn(): string => $controller->createFolder('image', '', $name),
            ), $name);
        }

        // the parent has to be an existing folder inside the root
        foreach (['missing', '..', '../file', '../../' . $outsideName, $this->outsideDir] as $parent) {
            self::assertSame('Parent folder does not exist.', $this->failureOf(
                static fn(): string => $controller->createFolder('image', $parent, 'new'),
            ), $parent);
        }
        self::assertSame([], $this->entriesOf($this->outsideDir));
        self::assertSame([], $this->entriesOf($this->tempUploadsDir . '/file'));

        // deleting: never the root itself, never anything outside
        mkdir($this->outsideDir . '/empty');
        self::assertSame('Cannot delete root media directory.', $this->failureOf(
            static fn(): string => $controller->deleteFolder('image', ''),
        ));
        foreach (['..', '../file', '../../' . $outsideName . '/empty', $this->outsideDir . '/empty'] as $folder) {
            self::assertSame('Target folder does not exist.', $this->failureOf(
                static fn(): string => $controller->deleteFolder('image', $folder),
            ), $folder);
        }
        self::assertDirectoryExists($this->outsideDir . '/empty');
        self::assertDirectoryExists($this->tempUploadsDir . '/file');
        self::assertDirectoryExists($this->tempUploadsDir . '/image');
    }

    public function testMovesFileBetweenFolders(): void
    {
        $controller = $this->controller();
        $folder = $controller->createFolder('image', '', 'Target');

        $stored = $controller->storeUploadedFile('image', '', $this->upload('move-me.png', $this->pngFile()), false);

        $moved = $controller->moveFile('image', $stored['relativePath'], $folder);
        self::assertSame('Target/move-me.png', $moved['relativePath']);
        self::assertSame(self::BASE_URL . 'image/Target/move-me.png', $moved['url']);
        self::assertCount(0, $controller->listDirectory('image', '')['files']);
        self::assertCount(1, $controller->listDirectory('image', $folder)['files']);

        // moving into the folder a file is already in changes nothing
        $same = $controller->moveFile('image', $moved['relativePath'], $folder);
        self::assertSame('Target/move-me.png', $same['relativePath']);

        $movedBack = $controller->moveFile('image', $moved['relativePath'], '');
        self::assertSame('move-me.png', $movedBack['relativePath']);
        self::assertCount(1, $controller->listDirectory('image', '')['files']);
        self::assertCount(0, $controller->listDirectory('image', $folder)['files']);

        // an existing file of the same name is never overwritten
        copy($this->pngFile(), $this->tempUploadsDir . '/image/Target/move-me.png');
        $renamed = $controller->moveFile('image', 'move-me.png', $folder);
        self::assertSame('Target/move-me-1.png', $renamed['relativePath']);
        self::assertFileExists($this->tempUploadsDir . '/image/Target/move-me.png');
    }

    public function testMoveCannotLeaveTheTypeRoot(): void
    {
        $controller = $this->controller();
        $outsideName = basename($this->outsideDir);

        $stored = $controller->storeUploadedFile('image', '', $this->upload('move-me.png', $this->pngFile()), false);
        $source = $this->tempUploadsDir . '/image/move-me.png';
        self::assertFileExists($source);

        // every one of these destinations exists as a real directory - just not inside the root
        $destinations = [
            '..',
            '../file',
            '..\\file',
            '..%2Ffile',
            '../../' . $outsideName,
            '..%2F..%2F' . $outsideName,
            $this->outsideDir,
            $this->tempUploadsDir . '/file',
        ];
        foreach ($destinations as $destination) {
            self::assertSame('Destination folder does not exist.', $this->failureOf(
                static fn(): array => $controller->moveFile('image', $stored['relativePath'], $destination),
            ), $destination);
            self::assertFileExists($source, 'moved away through: ' . $destination);
        }
        self::assertSame([], $this->filesBelow($this->outsideDir));
        self::assertSame([], $this->filesBelow($this->tempUploadsDir . '/file'));
        self::assertSame(['image/move-me.png'], $this->filesBelow($this->tempUploadsDir));

        // nor can a file from outside be pulled in
        $outsideFile = $this->outsideDir . '/secret.png';
        copy($this->pngFile(), $outsideFile);
        copy($this->pngFile(), $this->tempUploadsDir . '/file/other.png');
        foreach (['../../' . $outsideName . '/secret.png', '../file/other.png', $outsideFile] as $from) {
            self::assertSame('Source file does not exist.', $this->failureOf(
                static fn(): array => $controller->moveFile('image', $from, ''),
            ), $from);
        }
        self::assertFileExists($outsideFile);
        self::assertFileExists($this->tempUploadsDir . '/file/other.png');
        self::assertSame(['image/move-me.png'], array_values(array_filter(
            $this->filesBelow($this->tempUploadsDir),
            static fn(string $path): bool => str_starts_with($path, 'image/'),
        )));
    }

    public function testListingOfUnresolvableFolderFallsBackToTheRootCleanly(): void
    {
        $controller = $this->controller();
        $root = $controller->storeUploadedFile('image', '', $this->upload('root.png', $this->pngFile()), false);
        $sub = $controller->createFolder('image', '', 'sub');
        $inner = $controller->storeUploadedFile('image', $sub, $this->upload('inner.png', $this->pngFile()), false);
        self::assertSame(['root.png', 'sub/inner.png'], [$root['relativePath'], $inner['relativePath']]);

        foreach (['gone', 'sub/gone', '..', '../file', '.hidden', $this->outsideDir, "sub\0"] as $folder) {
            $listing = $controller->listDirectory('image', $folder);

            // the files of the root - under the name and with the URLs of the root
            self::assertSame('', $listing['folder'], $folder);
            self::assertSame(['sub'], $listing['folders'], $folder);
            self::assertCount(1, $listing['files'], $folder);
            self::assertSame('root.png', $listing['files'][0]['relativePath'], $folder);
            self::assertSame(self::BASE_URL . 'image/root.png', $listing['files'][0]['url'], $folder);
        }

        // spelling variants of an existing folder are normalized
        foreach (['sub', '/sub/', 'sub//', './sub', 'sub\\'] as $folder) {
            $listing = $controller->listDirectory('image', $folder);
            self::assertSame('sub', $listing['folder'], $folder);
            self::assertSame('sub/inner.png', $listing['files'][0]['relativePath'], $folder);
            self::assertSame(self::BASE_URL . 'image/sub/inner.png', $listing['files'][0]['url'], $folder);
        }
    }

    public function testLegacyFoldersWithSpacesAndUmlautsCanBeUsed(): void
    {
        $controller = $this->controller();

        // as left behind by the previous file browsers
        $legacy = 'my folder/Über uns';
        mkdir($this->tempUploadsDir . '/image/' . $legacy, 0o755, true);
        copy($this->pngFile(), $this->tempUploadsDir . '/image/' . $legacy . '/altes bild.png');

        self::assertSame(['my folder', 'my folder/Über uns'], $controller->listAllFolders('image'));
        self::assertSame(['my folder'], $controller->listDirectory('image', '')['folders']);

        $listing = $controller->listDirectory('image', $legacy);
        self::assertSame($legacy, $listing['folder']);
        self::assertCount(1, $listing['files']);
        self::assertSame($legacy . '/altes bild.png', $listing['files'][0]['relativePath']);
        self::assertSame(
            self::BASE_URL . 'image/my%20folder/%C3%9Cber%20uns/altes%20bild.png',
            $listing['files'][0]['url'],
        );
        self::assertTrue($listing['files'][0]['selectable']);

        // upload into, create below, move out of, and delete from it
        $stored = $controller->storeUploadedFile('image', $legacy, $this->upload('neu.png', $this->pngFile()), false);
        self::assertSame($legacy . '/neu.png', $stored['relativePath']);
        self::assertFileExists($this->tempUploadsDir . '/image/' . $legacy . '/neu.png');

        self::assertSame($legacy . '/2026', $controller->createFolder('image', $legacy, '2026'));
        self::assertSame($legacy, $controller->deleteFolder('image', $legacy . '/2026'));

        $moved = $controller->moveFile('image', $legacy . '/altes bild.png', 'my folder');
        self::assertSame('my folder/altes-bild.png', $moved['relativePath']);

        $controller->deleteFile('image', $stored['relativePath']);
        self::assertSame('my folder', $controller->deleteFolder('image', $legacy));
        self::assertDirectoryDoesNotExist($this->tempUploadsDir . '/image/' . $legacy);
    }

    public function testFilesOfOtherTypesAreListedUnselectableAndCanBeDeleted(): void
    {
        $controller = $this->controller();
        $folder = $controller->createFolder('image', '', 'old');
        $dir = $this->tempUploadsDir . '/image/old';

        file_put_contents($dir . '/drawing.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>');
        file_put_contents($dir . '/notes.txt', 'text');
        file_put_contents($dir . '/README', 'no extension');
        copy($this->pngFile(), $dir . '/photo.png');

        $listing = $controller->listDirectory('image', $folder);
        $byName = array_column($listing['files'], null, 'name');

        // nothing is hidden: the folder shows what keeps it from being empty
        self::assertSame(['drawing.svg', 'notes.txt', 'photo.png', 'README'], array_keys($byName));
        self::assertTrue($byName['photo.png']['selectable']);
        self::assertTrue($byName['photo.png']['isImage']);
        foreach (['drawing.svg', 'notes.txt', 'README'] as $name) {
            self::assertFalse($byName[$name]['selectable'], $name);
            self::assertFalse($byName[$name]['isImage'], $name);
        }

        // in the 'file' type a text file is fine
        file_put_contents($this->tempUploadsDir . '/file/notes.txt', 'text');
        $files = $controller->listDirectory('file', '')['files'];
        self::assertTrue($files[0]['selectable']);
        self::assertFalse($files[0]['isImage']);

        // they cannot be moved about ...
        foreach (['drawing.svg', 'notes.txt', 'README'] as $name) {
            self::assertStringStartsWith('This file cannot be moved', $this->failureOf(
                static fn(): array => $controller->moveFile('image', 'old/' . $name, ''),
            ), $name);
            self::assertFileExists($dir . '/' . $name);
        }

        // ... but can be deleted, after which the folder can go too
        foreach (array_keys($byName) as $name) {
            $controller->deleteFile('image', 'old/' . $name);
        }
        self::assertSame('', $controller->deleteFolder('image', $folder));
    }

    public function testServerConfigFilesCanBeNeitherDeletedNorMoved(): void
    {
        $controller = $this->controller();

        $secure = $this->tempUploadsDir . '/file/secure';
        mkdir($secure, 0o755);
        $protected = ['.htaccess', '.user.ini', 'web.config', 'index.php', 'index.html', 'Index.HTML', '.hidden.pdf'];
        foreach ($protected as $name) {
            file_put_contents($secure . '/' . $name, 'Require all denied');
        }
        mkdir($secure . '/.git');
        file_put_contents($secure . '/.git/config.pdf', 'x');
        copy($this->pdfFile(), $secure . '/contract.pdf');
        $target = $controller->createFolder('file', '', 'public');

        $paths = array_map(static fn(string $name): string => 'secure/' . $name, $protected);
        $paths[] = 'secure/%2Ehtaccess';
        $paths[] = 'secure%2F.htaccess';
        $paths[] = 'secure/./.htaccess';
        $paths[] = 'secure/.git/config.pdf';
        $paths[] = 'public/../secure/.htaccess';

        foreach ($paths as $path) {
            self::assertSame('Target file does not exist.', $this->failureOf(static function () use ($controller, $path): void {
                $controller->deleteFile('file', $path);
            }), $path);
            self::assertSame('Source file does not exist.', $this->failureOf(
                static fn(): array => $controller->moveFile('file', $path, $target),
            ), $path);
        }

        foreach ($protected as $name) {
            self::assertFileExists($secure . '/' . $name);
            self::assertSame('Require all denied', file_get_contents($secure . '/' . $name));
        }
        self::assertFileExists($secure . '/.git/config.pdf');
        self::assertSame([], $this->entriesOf($this->tempUploadsDir . '/file/public'));

        // they are not listed, and a hidden folder cannot be opened
        $listing = $controller->listDirectory('file', 'secure');
        self::assertSame(['contract.pdf'], array_column($listing['files'], 'name'));
        self::assertSame([], $listing['folders']);
        self::assertSame('', $controller->listDirectory('file', 'secure/.git')['folder']);

        // an ordinary file next to them moves as usual, the folder guarded by them stays
        $moved = $controller->moveFile('file', 'secure/contract.pdf', $target);
        self::assertSame('public/contract.pdf', $moved['relativePath']);
        self::assertSame(
            'Folder holds protected system files and cannot be deleted here.',
            $this->failureOf(static fn(): string => $controller->deleteFolder('file', 'secure')),
        );
        self::assertFileExists($secure . '/.htaccess');

        // and no name becomes one of them
        self::assertNull($controller->sanitizeFilename('.htaccess'));
        self::assertNull($controller->sanitizeFilename('web.config'));
        self::assertNull($controller->sanitizeFilename('index.php'));
        self::assertNull($controller->sanitizeFilename('índex.html'));
        self::assertNull($controller->sanitizeFilename('__index__.htm'));
        self::assertNull($controller->sanitizeFilename("shell\0.png"));
    }

    public function testMoveNeverStoresAFileUnderAnUnsanitizedName(): void
    {
        $controller = $this->controller();
        $root = $this->tempUploadsDir . '/image';
        $target = $controller->createFolder('image', '', 'Target');

        // legacy names: one that can be cleaned, some that cannot
        $gif = $this->tempFile('');
        $img = imagecreatetruecolor(4, 4);
        self::assertNotFalse($img);
        imagegif($img, $gif);
        copy($gif, $root . "/Bob's <pic>.gif");
        copy($gif, $root . '/noextension');
        copy($gif, $root . '/§§§.gif');
        copy($gif, $root . '/toolongextension.giffffffff');

        $moved = $controller->moveFile('image', "Bob's <pic>.gif", $target);
        self::assertSame('Bob-s-pic.gif', $moved['name']);
        self::assertSame('Target/Bob-s-pic.gif', $moved['relativePath']);
        self::assertFileExists($root . '/Target/Bob-s-pic.gif');
        self::assertFileDoesNotExist($root . "/Bob's <pic>.gif");

        foreach (['noextension', '§§§.gif', 'toolongextension.giffffffff'] as $name) {
            self::assertSame('This file cannot be moved: its name is not permitted.', $this->failureOf(
                static fn(): array => $controller->moveFile('image', $name, $target),
            ), $name);
            self::assertFileExists($root . '/' . $name);
        }

        // nothing but the one cleanly named file has arrived
        self::assertSame(['Bob-s-pic.gif'], $this->entriesOf($root . '/Target'));

        // such files can still be deleted
        $controller->deleteFile('image', '§§§.gif');
        self::assertFileDoesNotExist($root . '/§§§.gif');
    }

    public function testNonAsciiUploadNamesAreTransliterated(): void
    {
        $controller = $this->controller();

        self::assertSame('Uebersicht-2024.pdf', $controller->sanitizeFilename('Übersicht 2024.pdf'));
        self::assertSame('Aerger-Strasse-Oel.png', $controller->sanitizeFilename('Ärger & Straße – Öl.PNG'));
        self::assertSame('Creme-brulee-naive.jpg', $controller->sanitizeFilename('Crème brûlée naïve.jpg'));
        self::assertSame('plain_name-1.png', $controller->sanitizeFilename('plain_name-1.png'));
        self::assertSame('evil.png', $controller->sanitizeFilename('../../evil.png'));
        self::assertSame('evil.png', $controller->sanitizeFilename('C:\\temp\\evil.png'));

        $stored = $controller->storeUploadedFile('file', '', $this->upload('Übersicht 2024.pdf', $this->pdfFile()), false);
        self::assertSame('Uebersicht-2024.pdf', $stored['name']);
        self::assertSame(self::BASE_URL . 'file/Uebersicht-2024.pdf', $stored['url']);
        self::assertSame('application/pdf', $stored['mimeType']);
        self::assertFileExists($this->tempUploadsDir . '/file/Uebersicht-2024.pdf');

        // other scripts are romanized rather than dropped
        $cyrillic = $controller->storeUploadedFile('image', '', $this->upload('Привет мир.png', $this->pngFile()), false);
        self::assertMatchesRegularExpression('/^[A-Za-z][A-Za-z0-9-]+\.png$/', $cyrillic['name']);
        self::assertNotSame('.png', $cyrillic['name']);

        // a second upload of the same name does not replace the first
        $again = $controller->storeUploadedFile('file', '', $this->upload('Übersicht 2024.pdf', $this->pdfFile()), false);
        self::assertSame('Uebersicht-2024-1.pdf', $again['name']);
    }

    public function testNamesWithNothingUsableLeftGetAGeneratedName(): void
    {
        $controller = $this->controller();

        foreach (['§§§.png', '---.png', '!?.PNG', '☃.png'] as $name) {
            self::assertNull($controller->sanitizeFilename($name), $name);

            $stored = $controller->storeUploadedFile('image', '', $this->upload($name, $this->pngFile()), false);
            self::assertMatchesRegularExpression('/^file-\d{8}-\d{6}-[0-9a-f]{6}\.png$/', $stored['name'], $name);
            self::assertFileExists($this->tempUploadsDir . '/image/' . $stored['name']);
        }

        // the generated name does not let a forbidden type in
        self::assertSame('File extension is not permitted.', $this->failureOf(
            fn(): array => $controller->storeUploadedFile('image', '', $this->upload('§§§.php', $this->pngFile()), false),
        ));
        self::assertCount(4, $this->filesBelow($this->tempUploadsDir));
    }

    public function testUploadLimitFollowsPhpIniUnlessGiven(): void
    {
        self::assertSame(8 * 1024 * 1024, MediaManagerController::parseIniSize('8M'));
        self::assertSame(512 * 1024, MediaManagerController::parseIniSize('512k'));
        self::assertSame(2 * 1024 * 1024 * 1024, MediaManagerController::parseIniSize(' 2G '));
        self::assertSame(1048576, MediaManagerController::parseIniSize('1048576'));
        self::assertSame(0, MediaManagerController::parseIniSize('0'));
        self::assertSame(0, MediaManagerController::parseIniSize(''));
        self::assertSame(-1, MediaManagerController::parseIniSize('-1'));

        $limits = array_filter(
            [
                MediaManagerController::parseIniSize((string) ini_get('upload_max_filesize')),
                MediaManagerController::parseIniSize((string) ini_get('post_max_size')),
            ],
            static fn(int $bytes): bool => $bytes > 0,
        );
        $expected = $limits === [] ? PHP_INT_MAX : min($limits);

        self::assertSame($expected, MediaManagerController::iniUploadLimit());
        self::assertSame($expected, $this->controller()->maxFileSizeBytes());
        self::assertNotSame(10_485_760, $this->controller(64 * 1024 * 1024)->maxFileSizeBytes());
        self::assertSame(64 * 1024 * 1024, $this->controller(64 * 1024 * 1024)->maxFileSizeBytes());
        self::assertSame('64 MB', $this->controller(64 * 1024 * 1024)->maxFileSizeLabel());
        self::assertSame('1.5 MB', $this->controller(1_572_864)->maxFileSizeLabel());
        self::assertSame('', $this->controller(PHP_INT_MAX)->maxFileSizeLabel());

        // the limit is enforced, on the size the file really has
        $png = $this->pngFile();
        $size = (int) filesize($png);
        $strict = $this->controller($size - 1);

        $claimsToBeSmall = ['name' => 'big.png', 'tmp_name' => $png, 'size' => 1, 'error' => UPLOAD_ERR_OK];
        self::assertSame(
            'File exceeds the allowed size limit of ' . $strict->maxFileSizeLabel() . '.',
            $this->failureOf(static fn(): array => $strict->storeUploadedFile('image', '', $claimsToBeSmall, false)),
        );
        self::assertSame([], $this->filesBelow($this->tempUploadsDir));

        $exact = $this->controller($size);
        self::assertSame('big.png', $exact->storeUploadedFile('image', '', $this->upload('big.png', $png), false)['name']);

        // what PHP itself has refused is reported in the same terms
        $refusedByPhp = ['name' => 'huge.png', 'tmp_name' => '', 'size' => 0, 'error' => UPLOAD_ERR_INI_SIZE];
        self::assertStringStartsWith('File exceeds the allowed size limit', $this->failureOf(
            static fn(): array => $exact->storeUploadedFile('image', '', $refusedByPhp, true),
        ));
    }

    public function testDetectsPostBodyDiscardedByPhp(): void
    {
        $eightMb = 8 * 1024 * 1024;

        // body larger than post_max_size: PHP hands over nothing at all
        self::assertTrue(MediaManagerController::isPostBodyDiscarded('POST', $eightMb + 1, [], [], $eightMb));
        self::assertTrue(MediaManagerController::isPostBodyDiscarded('post', 50 * 1024 * 1024, [], [], $eightMb));

        self::assertFalse(MediaManagerController::isPostBodyDiscarded('POST', $eightMb, [], [], $eightMb));
        self::assertFalse(MediaManagerController::isPostBodyDiscarded('GET', $eightMb + 1, [], [], $eightMb));
        self::assertFalse(MediaManagerController::isPostBodyDiscarded('POST', $eightMb + 1, ['nonce' => 'x'], [], $eightMb));
        self::assertFalse(MediaManagerController::isPostBodyDiscarded('POST', $eightMb + 1, [], ['media_file' => []], $eightMb));
        self::assertFalse(MediaManagerController::isPostBodyDiscarded('POST', 0, [], [], $eightMb));
        // no limit configured
        self::assertFalse(MediaManagerController::isPostBodyDiscarded('POST', PHP_INT_MAX, [], [], 0));
    }

    public function testCreatedFilesAndFoldersCanBeReadByTheWebServer(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            self::markTestSkipped('POSIX permissions only.');
        }

        // even when the process runs with a restrictive umask
        $previousUmask = umask(0o077);
        try {
            $freshRoot = $this->sandboxDir . '/fresh-uploads';
            $controller = new MediaManagerController($freshRoot, self::BASE_URL);

            $folder = $controller->createFolder('image', '', 'public');
            $stored = $controller->storeUploadedFile('image', $folder, $this->upload('pic.png', $this->pngFile()), false);
            $moved = $controller->moveFile('image', $stored['relativePath'], '');
        } finally {
            umask($previousUmask);
        }

        self::assertSame(0o755, fileperms($freshRoot) & 0o777);
        self::assertSame(0o755, fileperms($freshRoot . '/image') & 0o777);
        self::assertSame(0o755, fileperms($freshRoot . '/image/public') & 0o777);
        self::assertSame(0o644, fileperms($freshRoot . '/image/' . $moved['relativePath']) & 0o777);
    }

    private function controller(?int $maxFileSizeBytes = null): MediaManagerController
    {
        return new MediaManagerController($this->tempUploadsDir, self::BASE_URL, null, $maxFileSizeBytes);
    }

    /**
     * Runs an operation that is expected to be refused and returns the message of the refusal.
     *
     * @param callable(): mixed $operation
     */
    private function failureOf(callable $operation): string
    {
        try {
            $operation();
        } catch (InvalidArgumentException|RuntimeException $e) {
            return $e->getMessage();
        } catch (Throwable $e) {
            self::fail('Unexpected ' . $e::class . ': ' . $e->getMessage());
        }

        self::fail('The operation was expected to be refused, but went through.');
    }

    /**
     * @return array{name: string, tmp_name: string, size: int, error: int}
     */
    private function upload(string $name, string $tmpFile): array
    {
        return [
            'name' => $name,
            'tmp_name' => $tmpFile,
            'size' => (int) filesize($tmpFile),
            'error' => UPLOAD_ERR_OK,
        ];
    }

    private function tempFile(string $content): string
    {
        $dir = $this->sandboxDir . '/tmp';
        if (!is_dir($dir)) {
            mkdir($dir, 0o750, true);
        }

        $path = $dir . '/' . bin2hex(random_bytes(6));
        file_put_contents($path, $content);

        return $path;
    }

    private function pngFile(): string
    {
        $path = $this->tempFile('');
        $img = imagecreatetruecolor(16, 16);
        self::assertNotFalse($img);
        imagepng($img, $path);

        return $path;
    }

    private function pdfFile(): string
    {
        return $this->tempFile("%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n");
    }

    /**
     * Names of the entries of a directory (without the dot entries), sorted.
     *
     * @return list<string>
     */
    private function entriesOf(string $dir): array
    {
        $entries = scandir($dir);
        self::assertNotFalse($entries);

        return array_values(array_diff($entries, ['.', '..']));
    }

    /**
     * Relative paths of all files (not directories) below a directory, sorted.
     *
     * @return list<string>
     */
    private function filesBelow(string $dir, string $prefix = ''): array
    {
        $files = [];
        foreach ($this->entriesOf($dir) as $entry) {
            $path = $dir . DIRECTORY_SEPARATOR . $entry;
            if (is_dir($path) && !is_link($path)) {
                $files = [...$files, ...$this->filesBelow($path, $prefix . $entry . '/')];
            } else {
                $files[] = $prefix . $entry;
            }
        }
        sort($files);

        return $files;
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
