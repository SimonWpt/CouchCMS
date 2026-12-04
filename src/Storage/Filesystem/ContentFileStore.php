<?php

declare(strict_types=1);

namespace CouchCMS\Storage\Filesystem;

use CouchCMS\Domain\FieldType;
use CouchCMS\Domain\PageRecord;
use CouchCMS\Domain\TemplateSchema;
use CouchCMS\Security\PathGuard;
use InvalidArgumentException;
use NoDiscard;
use RuntimeException;

/**
 * Atomic filesystem store for templates schemas, page JSON metadata, extracted markup/CSS/MD fields, and tiles.
 */
final readonly class ContentFileStore
{
    private string $contentRoot;

    private PathGuard $pathGuard;

    public function __construct(string $contentRoot, ?PathGuard $pathGuard = null)
    {
        if (!is_dir($contentRoot) && !@mkdir($contentRoot, 0o750, true)) {
            throw new RuntimeException('Unable to initialize content root directory.');
        }

        $resolved = realpath($contentRoot);
        if ($resolved === false || !is_dir($resolved)) {
            throw new RuntimeException('Unable to resolve content root directory.');
        }

        $this->contentRoot = rtrim($resolved, DIRECTORY_SEPARATOR);
        $this->pathGuard = $pathGuard ?? new PathGuard();
    }

    public function saveSchema(TemplateSchema $schema): string
    {
        $tplDir = $this->ensureTemplateDirectory($schema->name);
        $schemaPath = $tplDir . DIRECTORY_SEPARATOR . '_schema.json';
        $payload = json_encode($schema->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $this->atomicWrite($schemaPath, $payload . "\n");

        return $schemaPath;
    }

    #[NoDiscard]
    public function loadSchema(string $templateName): ?TemplateSchema
    {
        $safeTpl = $this->sanitizeSegment($templateName);
        if ($safeTpl === '') {
            return null;
        }

        $path = $this->pathGuard->confine($this->contentRoot, $safeTpl . '/_schema.json', true);
        if ($path === null || !is_file($path)) {
            return null;
        }

        $raw = file_get_contents($path);
        if ($raw === false) {
            return null;
        }

        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            return null;
        }

        $normalized = [];
        foreach ($decoded as $k => $v) {
            $normalized[(string) $k] = $v;
        }

        return TemplateSchema::fromArray($normalized);
    }

    /**
     * Persists page.json and extracts large/markup fields into fields/<name>.{html|md|css}.
     */
    public function savePage(PageRecord $page, ?TemplateSchema $schema = null): string
    {
        $safeSlug = $this->sanitizeSegment($page->slug);
        if ($safeSlug === '') {
            throw new InvalidArgumentException('Invalid page slug.');
        }

        $tplDir = $this->ensureTemplateDirectory($page->templateName);
        $pageDir = $tplDir . DIRECTORY_SEPARATOR . $safeSlug;
        if (!is_dir($pageDir) && !@mkdir($pageDir, 0o750, true)) {
            throw new RuntimeException('Unable to create page directory.');
        }
        @chmod($pageDir, 0o750);

        $inlineFields = [];
        $extractedRefs = [];
        $fieldsDir = $pageDir . DIRECTORY_SEPARATOR . 'fields';
        $activeExtractedFiles = [];

        foreach ($page->fields as $fieldName => $fieldValue) {
            $safeField = $this->sanitizeSegment($fieldName);
            if ($safeField === '') {
                continue;
            }

            $fieldDef = $schema?->getField($fieldName);
            $definedExt = $fieldDef?->storageExtension;
            $ext = $definedExt ?? $this->inferExtension($fieldName, $fieldValue);

            if ($ext !== null && is_string($fieldValue)) {
                if (!is_dir($fieldsDir) && !@mkdir($fieldsDir, 0o750, true)) {
                    throw new RuntimeException('Unable to create fields directory.');
                }
                @chmod($fieldsDir, 0o750);

                $filename = $safeField . '.' . $ext;
                $fieldPath = $fieldsDir . DIRECTORY_SEPARATOR . $filename;
                $this->atomicWrite($fieldPath, $fieldValue);
                $activeExtractedFiles[$filename] = true;
                $extractedRefs[$fieldName] = 'fields/' . $filename;
            } else {
                $inlineFields[$fieldName] = $fieldValue;
            }
        }

        // Remove stale extracted field files if removed/changed
        if (is_dir($fieldsDir)) {
            $existing = @scandir($fieldsDir) ?: [];
            foreach ($existing as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                if (!isset($activeExtractedFiles[$entry]) && is_file($fieldsDir . DIRECTORY_SEPARATOR . $entry)) {
                    @unlink($fieldsDir . DIRECTORY_SEPARATOR . $entry);
                }
            }
        }

        $recordData = $page->toArray();
        $recordData['fields'] = $inlineFields;
        if ($extractedRefs !== []) {
            $recordData['extracted_fields'] = $extractedRefs;
        }

        $pageJsonPath = $pageDir . DIRECTORY_SEPARATOR . 'page.json';
        $json = json_encode($recordData, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $this->atomicWrite($pageJsonPath, $json . "\n");

        return $pageJsonPath;
    }

    #[NoDiscard]
    public function loadPage(string $templateName, string $slug): ?PageRecord
    {
        $safeTpl = $this->sanitizeSegment($templateName);
        $safeSlug = $this->sanitizeSegment($slug);
        if ($safeTpl === '' || $safeSlug === '') {
            return null;
        }

        $pageDir = $this->pathGuard->confine($this->contentRoot, $safeTpl . '/' . $safeSlug, true);
        if ($pageDir === null) {
            return null;
        }

        $pageJsonPath = $pageDir . DIRECTORY_SEPARATOR . 'page.json';
        if (!is_file($pageJsonPath)) {
            return null;
        }

        $raw = file_get_contents($pageJsonPath);
        if ($raw === false) {
            return null;
        }

        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            return null;
        }

        $fields = [];
        if (is_array($decoded['fields'] ?? null)) {
            foreach ($decoded['fields'] as $k => $v) {
                $fields[(string) $k] = $v;
            }
        }

        if (is_array($decoded['extracted_fields'] ?? null)) {
            foreach ($decoded['extracted_fields'] as $fieldName => $relPath) {
                if (!is_string($relPath)) {
                    continue;
                }
                $confined = $this->pathGuard->confine($pageDir, $relPath, true);
                if ($confined !== null && is_file($confined)) {
                    $content = file_get_contents($confined);
                    if ($content !== false) {
                        $fields[(string) $fieldName] = $content;
                    }
                }
            }
        }

        $decoded['fields'] = $fields;
        $normalized = [];
        foreach ($decoded as $k => $v) {
            $normalized[(string) $k] = $v;
        }

        return PageRecord::fromArray($normalized);
    }

    public function deletePage(string $templateName, string $slug): void
    {
        $safeTpl = $this->sanitizeSegment($templateName);
        $safeSlug = $this->sanitizeSegment($slug);
        if ($safeTpl === '' || $safeSlug === '') {
            throw new InvalidArgumentException('Invalid template or slug for deletion.');
        }

        $pageDir = $this->pathGuard->confine($this->contentRoot, $safeTpl . '/' . $safeSlug, true);
        if ($pageDir === null || !is_dir($pageDir)) {
            return;
        }

        $this->removeDirRecursive($pageDir);
    }

    /**
     * @param array<string, mixed> $tileData
     */
    public function saveTile(string $tileSlug, array $tileData): string
    {
        $safeTile = $this->sanitizeSegment($tileSlug);
        if ($safeTile === '') {
            throw new InvalidArgumentException('Invalid tile slug.');
        }

        $tilesDir = $this->contentRoot . DIRECTORY_SEPARATOR . '_tiles';
        if (!is_dir($tilesDir) && !@mkdir($tilesDir, 0o750, true)) {
            throw new RuntimeException('Unable to create _tiles directory.');
        }
        @chmod($tilesDir, 0o750);

        $tilePath = $tilesDir . DIRECTORY_SEPARATOR . $safeTile . '.json';
        $json = json_encode($tileData, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $this->atomicWrite($tilePath, $json . "\n");

        return $tilePath;
    }

    /**
     * @return list<string>
     */
    #[NoDiscard]
    public function listTemplates(): array
    {
        $entries = @scandir($this->contentRoot) ?: [];
        $templates = [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || str_starts_with($entry, '_') || str_starts_with($entry, '.')) {
                continue;
            }
            $full = $this->contentRoot . DIRECTORY_SEPARATOR . $entry;
            if (is_dir($full) && !is_link($full)) {
                $templates[] = $entry;
            }
        }
        sort($templates, SORT_NATURAL);

        return $templates;
    }

    /**
     * @return list<string>
     */
    #[NoDiscard]
    public function listPageSlugs(string $templateName): array
    {
        $safeTpl = $this->sanitizeSegment($templateName);
        if ($safeTpl === '') {
            return [];
        }

        $tplDir = $this->pathGuard->confine($this->contentRoot, $safeTpl, true);
        if ($tplDir === null || !is_dir($tplDir)) {
            return [];
        }

        $entries = @scandir($tplDir) ?: [];
        $slugs = [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || str_starts_with($entry, '.') || str_starts_with($entry, '_')) {
                continue;
            }
            $full = $tplDir . DIRECTORY_SEPARATOR . $entry;
            if (is_dir($full) && is_file($full . DIRECTORY_SEPARATOR . 'page.json') && !is_link($full)) {
                $slugs[] = $entry;
            }
        }
        sort($slugs, SORT_NATURAL);

        return $slugs;
    }

    /**
     * Computes latest mtime and content SHA-256 hash over a page directory for Mtime/Hash sync detection.
     *
     * @return array{mtime: int, hash: string}|null
     */
    #[NoDiscard]
    public function computePageFingerprint(string $templateName, string $slug): ?array
    {
        $safeTpl = $this->sanitizeSegment($templateName);
        $safeSlug = $this->sanitizeSegment($slug);
        if ($safeTpl === '' || $safeSlug === '') {
            return null;
        }

        $pageDir = $this->pathGuard->confine($this->contentRoot, $safeTpl . '/' . $safeSlug, true);
        if ($pageDir === null || !is_file($pageDir . DIRECTORY_SEPARATOR . 'page.json')) {
            return null;
        }

        $ctx = hash_init('sha256');
        $maxMtime = filemtime($pageDir . DIRECTORY_SEPARATOR . 'page.json') ?: 0;

        $pageBytes = file_get_contents($pageDir . DIRECTORY_SEPARATOR . 'page.json');
        hash_update($ctx, 'page.json:' . ($pageBytes === false ? '' : $pageBytes));

        $fieldsDir = $pageDir . DIRECTORY_SEPARATOR . 'fields';
        if (is_dir($fieldsDir)) {
            $files = @scandir($fieldsDir) ?: [];
            sort($files);
            foreach ($files as $file) {
                if ($file === '.' || $file === '..') {
                    continue;
                }
                $fpath = $fieldsDir . DIRECTORY_SEPARATOR . $file;
                if (is_file($fpath)) {
                    $m = filemtime($fpath) ?: 0;
                    if ($m > $maxMtime) {
                        $maxMtime = $m;
                    }
                    $fbytes = file_get_contents($fpath);
                    hash_update($ctx, 'fields/' . $file . ':' . ($fbytes === false ? '' : $fbytes));
                }
            }
        }

        return [
            'mtime' => $maxMtime,
            'hash' => hash_final($ctx),
        ];
    }

    public function sanitizeSegment(string $name): string
    {
        $clean = preg_replace('/[^A-Za-z0-9._-]+/', '-', trim($name));
        $clean = trim((string) $clean, '.-_');
        if ($clean === '' || str_contains($clean, '..')) {
            return '';
        }

        return $clean;
    }

    private function ensureTemplateDirectory(string $templateName): string
    {
        $safeTpl = $this->sanitizeSegment($templateName);
        if ($safeTpl === '') {
            throw new InvalidArgumentException('Invalid template name.');
        }

        $tplDir = $this->contentRoot . DIRECTORY_SEPARATOR . $safeTpl;
        if (!is_dir($tplDir) && !@mkdir($tplDir, 0o750, true)) {
            throw new RuntimeException('Unable to create template content directory.');
        }
        @chmod($tplDir, 0o750);

        return $tplDir;
    }

    private function atomicWrite(string $targetPath, string $contents): void
    {
        $dir = dirname($targetPath);
        $tmp = tempnam($dir, 'cwc_');
        if ($tmp === false) {
            throw new RuntimeException('Unable to create temporary file in ' . $dir);
        }

        if (file_put_contents($tmp, $contents) === false) {
            @unlink($tmp);
            throw new RuntimeException('Unable to write temporary file.');
        }

        @chmod($tmp, 0o640);
        if (!@rename($tmp, $targetPath)) {
            @unlink($tmp);
            throw new RuntimeException('Unable to atomically move file to ' . $targetPath);
        }
    }

    private function inferExtension(string $fieldName, mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $lower = strtolower($fieldName);
        if (str_ends_with($lower, '_css') || $lower === 'css') {
            return FieldType::Css->extractedExtension();
        }
        if (str_ends_with($lower, '_md') || str_contains($lower, 'markdown')) {
            return FieldType::Markdown->extractedExtension();
        }
        if (strlen($value) > 256 || str_contains($value, "\n") || str_contains($value, '<')) {
            return FieldType::Richtext->extractedExtension();
        }

        return null;
    }

    private function removeDirRecursive(string $dir): void
    {
        $items = @scandir($dir) ?: [];
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($path) && !is_link($path)) {
                $this->removeDirRecursive($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
