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

    private string $uploadsRoot;

    private string $uploadsBaseUrl;

    private PathGuard $pathGuard;

    private int $maxFileSizeBytes;

    public function __construct(
        string $uploadsRoot,
        string $uploadsBaseUrl,
        ?PathGuard $pathGuard = null,
        int $maxFileSizeBytes = 10_485_760,
    ) {
        $resolvedRoot = realpath($uploadsRoot);
        if ($resolvedRoot === false || !is_dir($resolvedRoot)) {
            if (!is_dir($uploadsRoot) && !@mkdir($uploadsRoot, 0o750, true)) {
                throw new InvalidArgumentException('Invalid media uploads root directory.');
            }
            $resolvedRoot = realpath($uploadsRoot);
            if ($resolvedRoot === false) {
                throw new InvalidArgumentException('Could not resolve media uploads root directory.');
            }
        }

        $this->uploadsRoot = rtrim($resolvedRoot, DIRECTORY_SEPARATOR);
        $this->uploadsBaseUrl = rtrim($uploadsBaseUrl, '/') . '/';
        $this->pathGuard = $pathGuard ?? new PathGuard();
        $this->maxFileSizeBytes = max(1, $maxFileSizeBytes);
    }

    #[NoDiscard]
    public function normalizeType(string $type): string
    {
        return strtolower(trim($type)) === 'image' ? 'image' : 'file';
    }

    /**
     * @return array{
     *     type: string,
     *     folder: string,
     *     folders: list<string>,
     *     files: list<array{name: string, relativePath: string, url: string, size: int, modified: int, isImage: bool}>
     * }
     */
    #[NoDiscard]
    public function listDirectory(string $type, string $relativeFolder = ''): array
    {
        $normalizedType = $this->normalizeType($type);
        $typeRoot = $this->ensureTypeRoot($normalizedType);
        $cleanFolder = $this->sanitizeRelativeFolder($relativeFolder);

        $targetDir = $cleanFolder === ''
            ? $typeRoot
            : ($this->pathGuard->confine($typeRoot, $cleanFolder, true) ?? $typeRoot);

        if (!is_dir($targetDir)) {
            $targetDir = $typeRoot;
            $cleanFolder = '';
        }

        $entries = @scandir($targetDir);
        if ($entries === false) {
            throw new RuntimeException('Failed to read media directory.');
        }

        $folders = [];
        $files = [];
        $allowedExts = $normalizedType === 'image' ? self::IMAGE_EXTENSIONS : self::FILE_EXTENSIONS;

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || str_starts_with($entry, '.')) {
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
            if ($ext === '' || !in_array($ext, $allowedExts, true)) {
                continue;
            }

            $relativePath = ($cleanFolder !== '' ? $cleanFolder . '/' : '') . $entry;
            $files[] = [
                'name' => $entry,
                'relativePath' => $relativePath,
                'url' => $this->uploadsBaseUrl . $normalizedType . '/' . $this->encodeUrlPath($relativePath),
                'size' => (int) filesize($fullPath),
                'modified' => (int) filemtime($fullPath),
                'isImage' => in_array($ext, self::IMAGE_EXTENSIONS, true),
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
        if ($safeFolder === '') {
            throw new InvalidArgumentException('Invalid folder name.');
        }

        $cleanParent = $this->sanitizeRelativeFolder($parentRelativeFolder);
        $targetRelative = $cleanParent === '' ? $safeFolder : $cleanParent . '/' . $safeFolder;
        $confined = $this->pathGuard->confine($typeRoot, $targetRelative, false);
        if ($confined === null) {
            throw new InvalidArgumentException('Target folder escapes allowed upload root.');
        }

        if (!is_dir($confined) && !@mkdir($confined, 0o750, true)) {
            throw new RuntimeException('Unable to create folder.');
        }

        @chmod($confined, 0o750);

        return $targetRelative;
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
        $cleanFolder = $this->sanitizeRelativeFolder($relativeFolder);

        if ($cleanFolder === '') {
            throw new InvalidArgumentException('Cannot delete root media directory.');
        }

        $confined = $this->pathGuard->confine($typeRoot, $cleanFolder, true);
        if ($confined === null || !is_dir($confined) || is_link($confined)) {
            throw new InvalidArgumentException('Target folder does not exist.');
        }

        $entries = @scandir($confined);
        if ($entries === false) {
            throw new RuntimeException('Unable to inspect folder contents.');
        }

        foreach ($entries as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                throw new RuntimeException('Folder must be empty before deleting.');
            }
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
            throw new InvalidArgumentException('File upload failed with error code ' . $error . '.');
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

        if ($size <= 0 || $size > $this->maxFileSizeBytes) {
            throw new InvalidArgumentException('File exceeds allowed size limit.');
        }

        $normalizedType = $this->normalizeType($type);
        $typeRoot = $this->ensureTypeRoot($normalizedType);
        $cleanFolder = $this->sanitizeRelativeFolder($relativeFolder);

        $targetDir = $cleanFolder === ''
            ? $typeRoot
            : $this->pathGuard->confine($typeRoot, $cleanFolder, true);
        if ($targetDir === null || !is_dir($targetDir)) {
            throw new InvalidArgumentException('Destination folder does not exist.');
        }

        $safeFilename = $this->sanitizeFilename($origName);
        if ($safeFilename === null) {
            throw new InvalidArgumentException('Invalid filename.');
        }

        $ext = strtolower(pathinfo($safeFilename, PATHINFO_EXTENSION));
        $allowedExts = $normalizedType === 'image' ? self::IMAGE_EXTENSIONS : self::FILE_EXTENSIONS;
        if ($ext === '' || !in_array($ext, $allowedExts, true)) {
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

        @chmod($destination, 0o640);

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

        $confined = $this->pathGuard->confine($typeRoot, $relativeFilePath, true);
        if ($confined === null || !is_file($confined) || is_link($confined)) {
            throw new InvalidArgumentException('Target file does not exist.');
        }

        if (!@unlink($confined)) {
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

        $sourceFull = $this->pathGuard->confine($typeRoot, $sourceRelativeFilePath, true);
        if ($sourceFull === null || !is_file($sourceFull) || is_link($sourceFull)) {
            throw new InvalidArgumentException('Source file does not exist.');
        }

        $cleanTargetFolder = $this->sanitizeRelativeFolder($targetRelativeFolder);
        if (trim(str_replace(['\\', '/'], '', $targetRelativeFolder)) !== '' && $cleanTargetFolder === '') {
            throw new InvalidArgumentException('Invalid destination folder.');
        }

        $targetDir = $cleanTargetFolder === ''
            ? $typeRoot
            : $this->pathGuard->confine($typeRoot, $cleanTargetFolder, true);
        if ($targetDir === null || !is_dir($targetDir) || is_link($targetDir)) {
            throw new InvalidArgumentException('Destination folder does not exist.');
        }

        $currentDir = realpath(dirname($sourceFull));
        $baseName = basename($sourceFull);
        if ($currentDir !== false && $currentDir === $targetDir) {
            $rel = ($cleanTargetFolder !== '' ? $cleanTargetFolder . '/' : '') . $baseName;

            return [
                'name' => $baseName,
                'relativePath' => $rel,
                'url' => $this->uploadsBaseUrl . $normalizedType . '/' . $this->encodeUrlPath($rel),
            ];
        }

        $safeName = $this->sanitizeFilename($baseName) ?? $baseName;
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

    #[NoDiscard]
    public function sanitizeFilename(string $filename): ?string
    {
        $base = basename(str_replace('\\', '/', trim($filename)));
        if ($base === '' || str_starts_with($base, '.') || str_contains($base, "\0")) {
            return null;
        }

        $ext = strtolower(pathinfo($base, PATHINFO_EXTENSION));
        $nameOnly = pathinfo($base, PATHINFO_FILENAME);

        $cleanStem = preg_replace('/[^A-Za-z0-9_-]+/', '-', $nameOnly);
        $cleanStem = trim((string) $cleanStem, '-_');
        if ($cleanStem === '' || $ext === '' || preg_match('/^[a-z0-9]{1,8}$/', $ext) !== 1) {
            return null;
        }

        return $cleanStem . '.' . $ext;
    }

    private function ensureTypeRoot(string $normalizedType): string
    {
        $dir = $this->uploadsRoot . DIRECTORY_SEPARATOR . $normalizedType;
        if (!is_dir($dir) && !@mkdir($dir, 0o750, true)) {
            throw new RuntimeException('Could not initialize media subdirectory.');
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

    private function sanitizeRelativeFolder(string $folder): string
    {
        $normalized = str_replace('\\', '/', trim($folder));
        $segments = array_filter(
            explode('/', $normalized),
            static fn(string $seg): bool => !in_array($seg, ['', '.', '..'], true),
        );

        $safeSegments = [];
        foreach ($segments as $segment) {
            $clean = $this->sanitizeSingleSegment($segment);
            if ($clean === '') {
                return '';
            }
            $safeSegments[] = $clean;
        }

        return implode('/', $safeSegments);
    }

    private function sanitizeSingleSegment(string $segment): string
    {
        $trimmed = trim($segment);
        if ($trimmed === '' || str_starts_with($trimmed, '.') || str_contains($trimmed, "\0")) {
            return '';
        }

        $clean = preg_replace('/[^A-Za-z0-9._-]+/', '-', $trimmed);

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
