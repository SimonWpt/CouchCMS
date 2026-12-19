<?php

declare(strict_types=1);

namespace CouchCMS\Admin;

use CouchCMS\Security\PathGuard;
use finfo;
use InvalidArgumentException;
use NoDiscard;
use RuntimeException;

final readonly class MediaManagerController
{
    private const array IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif'];

    private const array FILE_EXTENSIONS = [
        'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif',
        'pdf', 'txt', 'csv', 'md', 'json',
        'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'odt', 'ods',
        'zip', 'gz', 'mp3', 'wav', 'mp4', 'webm', 'ogg',
    ];

    /**
     * @var array<string, list<string>>
     */
    private const array EXTENSION_MIME_MAP = [
        'jpg' => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png' => ['image/png'],
        'gif' => ['image/gif'],
        'webp' => ['image/webp'],
        'avif' => ['image/avif'],
        'pdf' => ['application/pdf'],
        'txt' => ['text/plain'],
        'csv' => ['text/plain', 'text/csv', 'application/csv'],
        'md' => ['text/plain', 'text/markdown'],
        'json' => ['application/json', 'text/plain'],
        'doc' => ['application/msword', 'application/x-ole-storage'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'],
        'xls' => ['application/vnd.ms-excel', 'application/x-ole-storage'],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip'],
        'ppt' => ['application/vnd.ms-powerpoint', 'application/x-ole-storage'],
        'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/zip'],
        'odt' => ['application/vnd.oasis.opendocument.text', 'application/zip'],
        'ods' => ['application/vnd.oasis.opendocument.spreadsheet', 'application/zip'],
        'zip' => ['application/zip', 'application/x-zip-compressed'],
        'gz' => ['application/gzip', 'application/x-gzip'],
        'mp3' => ['audio/mpeg'],
        'wav' => ['audio/wav', 'audio/x-wav'],
        'mp4' => ['video/mp4'],
        'webm' => ['video/webm', 'audio/webm'],
        'ogg' => ['audio/ogg', 'video/ogg', 'application/ogg'],
    ];

    /**
     * Files that configure or guard a directory on the web-server. They are never listed and
     * can be neither uploaded, deleted, moved nor produced as the result of a move.
     * (Any name starting with a dot is protected as well.)
     */
    private const array PROTECTED_FILENAMES = [
        '.htaccess', '.htpasswd', '.user.ini', 'php.ini', 'web.config',
        'index.php', 'index.html', 'index.htm',
    ];

    /** Permissions of what is created below the uploads root: it is served directly by the web-server. */
    private const int DIR_MODE = 0o755;

    private const int FILE_MODE = 0o644;

    private string $uploadsRoot;

    private string $uploadsBaseUrl;

    private PathGuard $pathGuard;

    private int $maxFileSizeBytes;

    /**
     * @param int|null $maxFileSizeBytes Largest upload accepted; null to go by the limits set in php.ini.
     */
    public function __construct(
        string $uploadsRoot,
        string $uploadsBaseUrl,
        ?PathGuard $pathGuard = null,
        ?int $maxFileSizeBytes = null,
    ) {
        $resolvedRoot = realpath($uploadsRoot);
        if ($resolvedRoot === false || !is_dir($resolvedRoot)) {
            if (!is_dir($uploadsRoot) && !@mkdir($uploadsRoot, self::DIR_MODE, true)) {
                throw new InvalidArgumentException('Invalid media uploads root directory.');
            }
            @chmod($uploadsRoot, self::DIR_MODE);
            $resolvedRoot = realpath($uploadsRoot);
            if ($resolvedRoot === false) {
                throw new InvalidArgumentException('Could not resolve media uploads root directory.');
            }
        }

        $this->uploadsRoot = rtrim($resolvedRoot, DIRECTORY_SEPARATOR);
        $this->uploadsBaseUrl = rtrim($uploadsBaseUrl, '/') . '/';
        $this->pathGuard = $pathGuard ?? new PathGuard();
        $this->maxFileSizeBytes = max(1, $maxFileSizeBytes ?? self::iniUploadLimit());
    }

    /**
     * The largest file PHP itself lets through, in bytes: the smaller of upload_max_filesize
     * and post_max_size (PHP_INT_MAX if neither sets a limit).
     */
    #[NoDiscard]
    public static function iniUploadLimit(): int
    {
        $limits = array_filter(
            [
                self::parseIniSize((string) ini_get('upload_max_filesize')),
                self::parseIniSize((string) ini_get('post_max_size')),
            ],
            static fn(int $bytes): bool => $bytes > 0,
        );

        return $limits === [] ? PHP_INT_MAX : min($limits);
    }

    /**
     * Converts a php.ini size ("8M", "512K", "1G", "1048576") into bytes; 0 or less means "no limit".
     */
    #[NoDiscard]
    public static function parseIniSize(string $value): int
    {
        $value = trim($value);
        if ($value === '' || preg_match('/^(-?\d+)\s*([KMG]?)/i', $value, $m) !== 1) {
            return 0;
        }

        $bytes = (float) $m[1];
        $bytes *= match (strtoupper($m[2])) {
            'G' => 1024 ** 3,
            'M' => 1024 ** 2,
            'K' => 1024,
            default => 1,
        };

        return $bytes >= (float) PHP_INT_MAX ? PHP_INT_MAX : (int) $bytes;
    }

    /**
     * Tells whether a POST request was discarded by PHP because its body exceeded post_max_size
     * (PHP then hands over empty $_POST and $_FILES, so nothing else reveals what went wrong).
     *
     * @param array<array-key, mixed> $post
     * @param array<array-key, mixed> $files
     */
    #[NoDiscard]
    public static function isPostBodyDiscarded(
        string $requestMethod,
        int $contentLength,
        array $post,
        array $files,
        ?int $postMaxSize = null,
    ): bool {
        $postMaxSize ??= self::parseIniSize((string) ini_get('post_max_size'));

        return strtoupper($requestMethod) === 'POST'
            && $post === []
            && $files === []
            && $postMaxSize > 0
            && $contentLength > $postMaxSize;
    }

    #[NoDiscard]
    public function maxFileSizeBytes(): int
    {
        return $this->maxFileSizeBytes;
    }

    /**
     * The upload limit in readable form ("8 MB"); '' if there is none.
     */
    #[NoDiscard]
    public function maxFileSizeLabel(): string
    {
        return $this->maxFileSizeBytes === PHP_INT_MAX ? '' : $this->formatBytes($this->maxFileSizeBytes);
    }

    #[NoDiscard]
    public function normalizeType(string $type): string
    {
        return strtolower(trim($type)) === 'image' ? 'image' : 'file';
    }

    /**
     * Lists a folder of the given media type.
     *
     * Any existing directory below the type root can be listed, whatever its name (folders created
     * by earlier file browsers may contain spaces, umlauts etc.). A folder that does not exist or
     * cannot be resolved yields the listing of the root instead (with "folder" reset accordingly).
     *
     * All files are listed so that the folder shows what it really contains (and can be emptied),
     * but only those of a permitted type are "selectable".
     *
     * @return array{
     *     type: string,
     *     folder: string,
     *     folders: list<string>,
     *     files: list<array{name: string, relativePath: string, url: string, size: int, modified: int, isImage: bool, selectable: bool}>
     * }
     */
    #[NoDiscard]
    public function listDirectory(string $type, string $relativeFolder = ''): array
    {
        $normalizedType = $this->normalizeType($type);
        $typeRoot = $this->ensureTypeRoot($normalizedType);

        [$targetDir, $cleanFolder] = $this->resolveFolder($typeRoot, $relativeFolder) ?? [$typeRoot, ''];

        $entries = @scandir($targetDir);
        if ($entries === false) {
            throw new RuntimeException('Failed to read media directory.');
        }

        $folders = [];
        $files = [];
        $allowedExts = $this->allowedExtensions($normalizedType);

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || $this->isProtectedName($entry)) {
                continue;
            }

            $fullPath = $targetDir . DIRECTORY_SEPARATOR . $entry;
            if (is_link($fullPath)) {
                continue;
            }

            if (is_dir($fullPath)) {
                $folders[] = $entry;
                continue;
            }

            if (!is_file($fullPath)) {
                continue;
            }

            $ext = strtolower(pathinfo($entry, PATHINFO_EXTENSION));
            $selectable = $ext !== '' && in_array($ext, $allowedExts, true);

            $relativePath = ($cleanFolder !== '' ? $cleanFolder . '/' : '') . $entry;
            $files[] = [
                'name' => $entry,
                'relativePath' => $relativePath,
                'url' => $this->uploadsBaseUrl . $normalizedType . '/' . $this->encodeUrlPath($relativePath),
                'size' => (int) filesize($fullPath),
                'modified' => (int) filemtime($fullPath),
                'isImage' => $selectable && in_array($ext, self::IMAGE_EXTENSIONS, true),
                'selectable' => $selectable,
            ];
        }

        sort($folders, SORT_NATURAL | SORT_FLAG_CASE);
        usort(
            $files,
            static fn(array $a, array $b): int => strnatcasecmp($a['name'], $b['name']),
        );

        return [
            'type' => $normalizedType,
            'folder' => $cleanFolder,
            'folders' => $folders,
            'files' => $files,
        ];
    }

    #[NoDiscard]
    public function createFolder(string $type, string $parentRelativeFolder, string $newFolderName): string
    {
        $normalizedType = $this->normalizeType($type);
        $typeRoot = $this->ensureTypeRoot($normalizedType);

        $safeFolder = $this->sanitizeSingleSegment($newFolderName);
        if ($safeFolder === '' || $this->isProtectedName($safeFolder)) {
            throw new InvalidArgumentException('Invalid folder name.');
        }

        $parent = $this->resolveFolder($typeRoot, $parentRelativeFolder);
        if ($parent === null) {
            throw new InvalidArgumentException('Parent folder does not exist.');
        }
        [$parentDir, $cleanParent] = $parent;

        $confined = $this->pathGuard->confine($parentDir, $safeFolder, false);
        if ($confined === null) {
            throw new InvalidArgumentException('Target folder escapes allowed upload root.');
        }

        if (!is_dir($confined) && !@mkdir($confined, self::DIR_MODE, true)) {
            throw new RuntimeException('Unable to create folder.');
        }

        @chmod($confined, self::DIR_MODE);

        return $cleanParent === '' ? $safeFolder : $cleanParent . '/' . $safeFolder;
    }

    /**
     * Lists all nested subfolders under the media type root in natural tree order.
     *
     * @return list<string>
     */
    #[NoDiscard]
    public function listAllFolders(string $type): array
    {
        $normalizedType = $this->normalizeType($type);
        $typeRoot = $this->ensureTypeRoot($normalizedType);

        $folders = [];
        $this->collectSubfolders($typeRoot, '', $folders);
        usort($folders, strnatcasecmp(...));

        return $folders;
    }

    #[NoDiscard]
    public function deleteFolder(string $type, string $relativeFolder): string
    {
        $normalizedType = $this->normalizeType($type);
        $typeRoot = $this->ensureTypeRoot($normalizedType);

        $resolved = $this->resolveFolder($typeRoot, $relativeFolder);
        if ($resolved === null) {
            throw new InvalidArgumentException('Target folder does not exist.');
        }
        [$confined, $cleanFolder] = $resolved;

        if ($cleanFolder === '') {
            throw new InvalidArgumentException('Cannot delete root media directory.');
        }

        $entries = @scandir($confined);
        if ($entries === false) {
            throw new RuntimeException('Unable to inspect folder contents.');
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            if ($this->isProtectedName($entry)) {
                throw new RuntimeException('Folder holds protected system files and cannot be deleted here.');
            }

            throw new RuntimeException('Folder must be empty before deleting.');
        }

        if (!@rmdir($confined)) {
            throw new RuntimeException('Unable to delete folder.');
        }

        $parts = explode('/', $cleanFolder);
        array_pop($parts);

        return implode('/', $parts);
    }

    /**
     * @param array{name?: string, tmp_name?: string, size?: int, error?: int} $uploadedFile
     * @return array{name: string, relativePath: string, url: string, mimeType: string, size: int}
     */
    #[NoDiscard]
    public function storeUploadedFile(
        string $type,
        string $relativeFolder,
        array $uploadedFile,
        bool $isFromUploadFunction = true,
    ): array {
        $error = (int) ($uploadedFile['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($error !== UPLOAD_ERR_OK) {
            throw new InvalidArgumentException($this->uploadErrorMessage($error));
        }

        $tmpName = (string) ($uploadedFile['tmp_name'] ?? '');
        $origName = (string) ($uploadedFile['name'] ?? '');
        $size = (int) ($uploadedFile['size'] ?? 0);

        if ($tmpName === '' || !is_file($tmpName)) {
            throw new InvalidArgumentException('Uploaded temporary file not found.');
        }

        if ($isFromUploadFunction && !is_uploaded_file($tmpName)) {
            throw new InvalidArgumentException('Invalid upload source.');
        }

        // go by what has actually arrived rather than by what the request claims
        $actualSize = @filesize($tmpName);
        if ($actualSize !== false) {
            $size = $actualSize;
        }

        if ($size <= 0) {
            throw new InvalidArgumentException('The uploaded file is empty.');
        }

        if ($size > $this->maxFileSizeBytes) {
            throw new InvalidArgumentException($this->sizeLimitMessage());
        }

        $normalizedType = $this->normalizeType($type);
        $typeRoot = $this->ensureTypeRoot($normalizedType);

        // The destination has to be an existing folder: never fall back to the root silently.
        $resolved = $this->resolveFolder($typeRoot, $relativeFolder);
        if ($resolved === null) {
            throw new InvalidArgumentException('Destination folder does not exist.');
        }
        [$targetDir, $cleanFolder] = $resolved;

        $safeFilename = $this->sanitizeFilename($origName);
        if ($safeFilename === null) {
            // Nothing usable is left of the name itself (e.g. it consisted of symbols only):
            // as long as it has a proper extension, store the file under a generated name.
            $parts = $this->splitFilename($origName);
            if ($parts === null) {
                throw new InvalidArgumentException('Invalid filename.');
            }
            $safeFilename = 'file-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.' . $parts[1];
        }

        $ext = strtolower(pathinfo($safeFilename, PATHINFO_EXTENSION));
        if ($ext === '' || !in_array($ext, $this->allowedExtensions($normalizedType), true)) {
            throw new InvalidArgumentException('File extension is not permitted.');
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $detectedMime = $finfo->file($tmpName);
        if (!is_string($detectedMime) || !$this->isMimeAllowedForExtension($ext, $detectedMime)) {
            throw new InvalidArgumentException('Detected MIME type does not match allowed file type.');
        }

        if (in_array($ext, self::IMAGE_EXTENSIONS, true) && @getimagesize($tmpName) === false) {
            throw new InvalidArgumentException('Uploaded file is not a valid image.');
        }

        $finalName = $this->resolveUniqueFilename($targetDir, $safeFilename);
        $destination = $this->pathGuard->confine($targetDir, $finalName, false);
        if ($destination === null) {
            throw new InvalidArgumentException('Destination path escapes allowed directory.');
        }

        $moved = $isFromUploadFunction
            ? @move_uploaded_file($tmpName, $destination)
            : @rename($tmpName, $destination);

        if (!$moved) {
            if (!$isFromUploadFunction && @copy($tmpName, $destination)) {
                @unlink($tmpName);
            } else {
                throw new RuntimeException('Failed to persist uploaded file.');
            }
        }

        @chmod($destination, self::FILE_MODE);

        $relativePath = ($cleanFolder !== '' ? $cleanFolder . '/' : '') . $finalName;

        return [
            'name' => $finalName,
            'relativePath' => $relativePath,
            'url' => $this->uploadsBaseUrl . $normalizedType . '/' . $this->encodeUrlPath($relativePath),
            'mimeType' => $detectedMime,
            'size' => (int) filesize($destination),
        ];
    }

    public function deleteFile(string $type, string $relativeFilePath): void
    {
        $normalizedType = $this->normalizeType($type);
        $typeRoot = $this->ensureTypeRoot($normalizedType);

        $resolved = $this->resolveFile($typeRoot, $relativeFilePath);
        if ($resolved === null) {
            throw new InvalidArgumentException('Target file does not exist.');
        }

        if (!@unlink($resolved[0])) {
            throw new RuntimeException('Unable to delete file.');
        }
    }

    /**
     * Moves an existing file safely into another folder within the same media type root.
     *
     * @return array{name: string, relativePath: string, url: string}
     */
    #[NoDiscard]
    public function moveFile(string $type, string $sourceRelativeFilePath, string $targetRelativeFolder): array
    {
        $normalizedType = $this->normalizeType($type);
        $typeRoot = $this->ensureTypeRoot($normalizedType);

        $source = $this->resolveFile($typeRoot, $sourceRelativeFilePath);
        if ($source === null) {
            throw new InvalidArgumentException('Source file does not exist.');
        }
        $sourceFull = $source[0];

        $target = $this->resolveFolder($typeRoot, $targetRelativeFolder);
        if ($target === null) {
            throw new InvalidArgumentException('Destination folder does not exist.');
        }
        [$targetDir, $cleanTargetFolder] = $target;

        $baseName = basename($sourceFull);
        if (dirname($sourceFull) === $targetDir) {
            $rel = ($cleanTargetFolder !== '' ? $cleanTargetFolder . '/' : '') . $baseName;

            return [
                'name' => $baseName,
                'relativePath' => $rel,
                'url' => $this->uploadsBaseUrl . $normalizedType . '/' . $this->encodeUrlPath($rel),
            ];
        }

        // Only files of a permitted type travel, and only under a clean name: a file is never
        // stored under a name that has not passed the sanitizer.
        $safeName = $this->sanitizeFilename($baseName);
        if ($safeName === null) {
            throw new InvalidArgumentException('This file cannot be moved: its name is not permitted.');
        }

        $ext = strtolower(pathinfo($safeName, PATHINFO_EXTENSION));
        if (!in_array($ext, $this->allowedExtensions($normalizedType), true)) {
            throw new InvalidArgumentException('This file cannot be moved: its type is not permitted.');
        }

        $finalName = $this->resolveUniqueFilename($targetDir, $safeName);
        $destFull = $this->pathGuard->confine($targetDir, $finalName, false);
        if ($destFull === null) {
            throw new InvalidArgumentException('Destination path escapes allowed directory.');
        }

        if (!@rename($sourceFull, $destFull)) {
            throw new RuntimeException('Unable to move file.');
        }

        $newRelativePath = ($cleanTargetFolder !== '' ? $cleanTargetFolder . '/' : '') . $finalName;

        return [
            'name' => $finalName,
            'relativePath' => $newRelativePath,
            'url' => $this->uploadsBaseUrl . $normalizedType . '/' . $this->encodeUrlPath($newRelativePath),
        ];
    }

    /**
     * Returns a safe name for a file ("Übersicht 2024.pdf" => "Uebersicht-2024.pdf"), or null if the
     * name is unusable: empty, a dotfile, without a proper extension, a protected system name,
     * or with nothing left of it after cleaning.
     */
    #[NoDiscard]
    public function sanitizeFilename(string $filename): ?string
    {
        $parts = $this->splitFilename($filename);
        if ($parts === null) {
            return null;
        }

        $cleanStem = preg_replace(['/[^A-Za-z0-9_-]+/', '/-{2,}/'], '-', $this->transliterate($parts[0]));
        $cleanStem = trim((string) $cleanStem, '-_');
        if ($cleanStem === '') {
            return null;
        }

        $name = $cleanStem . '.' . $parts[1];

        return $this->isProtectedName($name) ? null : $name;
    }

    /**
     * Splits a file name into [stem, lower-case extension]; null unless it is a plain,
     * visible file name with a proper extension.
     *
     * @return array{0: string, 1: string}|null
     */
    private function splitFilename(string $filename): ?array
    {
        $base = basename(str_replace('\\', '/', trim($filename)));
        if ($base === '' || str_starts_with($base, '.') || str_contains($base, "\0")) {
            return null;
        }

        $ext = strtolower(pathinfo($base, PATHINFO_EXTENSION));
        if ($ext === '' || preg_match('/^[a-z0-9]{1,8}$/', $ext) !== 1) {
            return null;
        }

        return [pathinfo($base, PATHINFO_FILENAME), $ext];
    }

    /**
     * Brings text into plain ASCII where a transliteration exists (ü => ue, é => e, я => a ...).
     */
    private function transliterate(string $text): string
    {
        if ($text === '' || preg_match('/[^\x20-\x7E]/', $text) !== 1) {
            return $text;
        }

        foreach (['de-ASCII; Any-Latin; Latin-ASCII', 'Any-Latin; Latin-ASCII'] as $rules) {
            $result = @transliterator_transliterate($rules, $text);
            if (is_string($result) && $result !== '') {
                return $result;
            }
        }

        return $text;
    }

    private function isProtectedName(string $name): bool
    {
        return str_starts_with($name, '.') || in_array(strtolower($name), self::PROTECTED_FILENAMES, true);
    }

    /**
     * @return list<string>
     */
    private function allowedExtensions(string $normalizedType): array
    {
        return $normalizedType === 'image' ? self::IMAGE_EXTENSIONS : self::FILE_EXTENSIONS;
    }

    /**
     * Resolves a folder given relative to the type root.
     *
     * Returns [real absolute path, real relative path ('' for the root itself)] of an existing
     * directory inside the type root - whatever it is named - or null if there is no such folder
     * (it does not exist, is hidden or resolves to somewhere outside the root).
     *
     * @return array{0: string, 1: string}|null
     */
    private function resolveFolder(string $typeRoot, string $relativeFolder): ?array
    {
        $segments = $this->pathSegments($relativeFolder);
        if ($segments === null) {
            return null;
        }
        if ($segments === []) {
            return [$typeRoot, ''];
        }

        $resolved = $this->pathGuard->confine($typeRoot, implode('/', $segments), true);
        if ($resolved === null || !is_dir($resolved)) {
            return null;
        }

        $relative = $this->relativeToRoot($typeRoot, $resolved);
        if ($relative === null) {
            return null;
        }

        return [$resolved, $relative];
    }

    /**
     * Resolves a file given relative to the type root.
     *
     * Returns [absolute path, clean relative path] of an existing regular file inside the type
     * root, or null if there is none that may be touched: missing, a symlink, escaping the root,
     * hidden, or a protected system file (.htaccess etc.).
     *
     * @return array{0: string, 1: string}|null
     */
    private function resolveFile(string $typeRoot, string $relativeFilePath): ?array
    {
        $segments = $this->pathSegments($relativeFilePath);
        if ($segments === null || $segments === []) {
            return null;
        }

        $lexical = $typeRoot . DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $segments);
        if (is_link($lexical)) {
            return null;
        }

        $resolved = $this->pathGuard->confine($typeRoot, implode('/', $segments), true);
        if ($resolved === null || !is_file($resolved)) {
            return null;
        }

        $relative = $this->relativeToRoot($typeRoot, $resolved);
        if ($relative === null || $relative === '') {
            return null;
        }

        return [$resolved, $relative];
    }

    /**
     * Splits a user-supplied relative path into segments. Null if it contains a null-byte,
     * a dot-dot or a hidden/protected segment.
     *
     * @return list<string>|null
     */
    private function pathSegments(string $relativePath): ?array
    {
        if (str_contains($relativePath, "\0")) {
            return null;
        }

        $segments = [];
        foreach (explode('/', str_replace('\\', '/', $relativePath)) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..' || $this->isProtectedName($segment)) {
                return null;
            }
            $segments[] = $segment;
        }

        return $segments;
    }

    /**
     * Expresses a resolved path relative to the type root ('' for the root itself), using forward
     * slashes. Null if it is not inside the root or if any of its components is hidden/protected -
     * the check is made on the real path, whatever form the request used to spell it.
     */
    private function relativeToRoot(string $typeRoot, string $resolvedPath): ?string
    {
        if ($resolvedPath === $typeRoot) {
            return '';
        }

        $prefix = $typeRoot . DIRECTORY_SEPARATOR;
        if (!str_starts_with($resolvedPath, $prefix)) {
            return null;
        }

        $segments = explode(DIRECTORY_SEPARATOR, substr($resolvedPath, strlen($prefix)));
        foreach ($segments as $segment) {
            if ($segment === '' || $this->isProtectedName($segment)) {
                return null;
            }
        }

        return implode('/', $segments);
    }

    private function uploadErrorMessage(int $error): string
    {
        return match ($error) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => $this->sizeLimitMessage(),
            UPLOAD_ERR_PARTIAL => 'The file was only partially uploaded.',
            UPLOAD_ERR_NO_FILE => 'No file was uploaded.',
            UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE => 'The server could not store the uploaded file.',
            default => 'File upload failed with error code ' . $error . '.',
        };
    }

    private function sizeLimitMessage(): string
    {
        $label = $this->maxFileSizeLabel();

        return $label === ''
            ? 'File exceeds the allowed size limit.'
            : 'File exceeds the allowed size limit of ' . $label . '.';
    }

    private function formatBytes(int $bytes): string
    {
        if ($bytes >= 1024 ** 3) {
            return rtrim(rtrim(number_format($bytes / 1024 ** 3, 1, '.', ''), '0'), '.') . ' GB';
        }
        if ($bytes >= 1024 ** 2) {
            return rtrim(rtrim(number_format($bytes / 1024 ** 2, 1, '.', ''), '0'), '.') . ' MB';
        }
        if ($bytes >= 1024) {
            return rtrim(rtrim(number_format($bytes / 1024, 1, '.', ''), '0'), '.') . ' KB';
        }

        return $bytes . ' bytes';
    }

    private function ensureTypeRoot(string $normalizedType): string
    {
        $dir = $this->uploadsRoot . DIRECTORY_SEPARATOR . $normalizedType;
        if (!is_dir($dir)) {
            if (!@mkdir($dir, self::DIR_MODE, true)) {
                throw new RuntimeException('Could not initialize media subdirectory.');
            }
            @chmod($dir, self::DIR_MODE);
        }

        $resolved = realpath($dir);
        if ($resolved === false || !is_dir($resolved)) {
            throw new RuntimeException('Could not resolve media subdirectory.');
        }

        return $resolved;
    }

    /**
     * @param list<string> $folders
     */
    private function collectSubfolders(string $baseDir, string $prefix, array &$folders): void
    {
        $entries = @scandir($baseDir);
        if ($entries === false) {
            return;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || str_starts_with($entry, '.')) {
                continue;
            }
            $full = $baseDir . DIRECTORY_SEPARATOR . $entry;
            if (is_link($full) || !is_dir($full)) {
                continue;
            }
            $rel = $prefix === '' ? $entry : $prefix . '/' . $entry;
            $folders[] = $rel;
            $this->collectSubfolders($full, $rel, $folders);
        }
    }

    /**
     * Cleans the name of a folder that is about to be created ('' if nothing usable is left).
     */
    private function sanitizeSingleSegment(string $segment): string
    {
        $trimmed = trim($segment);
        if ($trimmed === '' || str_starts_with($trimmed, '.') || str_contains($trimmed, "\0")) {
            return '';
        }

        $clean = preg_replace(
            ['/[^A-Za-z0-9._-]+/', '/-{2,}/', '/\.{2,}/'],
            ['-', '-', '.'],
            $this->transliterate($trimmed),
        );

        return trim((string) $clean, '.-_');
    }

    private function isMimeAllowedForExtension(string $ext, string $mimeType): bool
    {
        $allowed = self::EXTENSION_MIME_MAP[$ext] ?? [];

        return in_array(strtolower(trim($mimeType)), $allowed, true);
    }

    private function resolveUniqueFilename(string $dir, string $filename): string
    {
        if (!file_exists($dir . DIRECTORY_SEPARATOR . $filename)) {
            return $filename;
        }

        $ext = pathinfo($filename, PATHINFO_EXTENSION);
        $stem = pathinfo($filename, PATHINFO_FILENAME);

        for ($i = 1; $i <= 9999; ++$i) {
            $candidate = $stem . '-' . $i . '.' . $ext;
            if (!file_exists($dir . DIRECTORY_SEPARATOR . $candidate)) {
                return $candidate;
            }
        }

        return $stem . '-' . bin2hex(random_bytes(4)) . '.' . $ext;
    }

    private function encodeUrlPath(string $relativePath): string
    {
        $segments = array_map(
            rawurlencode(...),
            explode('/', $relativePath),
        );

        return implode('/', $segments);
    }
}
