<?php

declare(strict_types=1);

namespace CouchCMS\Storage\Filesystem;

use CouchCMS\Domain\FieldType;
use CouchCMS\Domain\PageRecord;
use CouchCMS\Domain\TemplateSchema;
use CouchCMS\Security\PathGuard;
use InvalidArgumentException;
use JsonException;
use NoDiscard;
use RuntimeException;

/**
 * Atomic filesystem store for templates schemas, page JSON metadata, extracted markup/CSS/MD fields, and tiles.
 *
 * Layout: content/<template-dir>/_schema.json and content/<template-dir>/<page-dir>/page.json (+ fields/*).
 * Directory names are produced by {@see self::encodeSegment()}, which is injective: two different template
 * or page names never share a directory. The real names always live inside _schema.json / page.json; the
 * enumeration methods read them from there instead of deriving them from directory names.
 */
final readonly class ContentFileStore
{
    private const int JSON_WRITE_FLAGS = JSON_PRETTY_PRINT
        | JSON_UNESCAPED_SLASHES
        | JSON_UNESCAPED_UNICODE
        | JSON_INVALID_UTF8_SUBSTITUTE
        | JSON_PARTIAL_OUTPUT_ON_ERROR;

    private const int MAX_SEGMENT_BYTES = 180;

    private string $contentRoot;

    private PathGuard $pathGuard;

    public function __construct(string $contentRoot, ?PathGuard $pathGuard = null)
    {
        if (!is_dir($contentRoot) && !@mkdir($contentRoot, 0o770, true) && !is_dir($contentRoot)) {
            throw new RuntimeException('Unable to initialize content root directory.');
        }

        $resolved = realpath($contentRoot);
        if ($resolved === false || !is_dir($resolved)) {
            throw new RuntimeException('Unable to resolve content root directory.');
        }

        $this->contentRoot = rtrim($resolved, DIRECTORY_SEPARATOR);
        $this->pathGuard = $pathGuard ?? new PathGuard();
    }

    public function contentRoot(): string
    {
        return $this->contentRoot;
    }

    /**
     * Injective mapping of a template, page or field name onto one safe path segment.
     *
     * Names made of [A-Za-z0-9._-] stay readable as they are. Every other byte becomes "~xx" (lower-case hex),
     * e.g. "news/index.php" => "news~2findex.php". A leading "." or "_" (reserved for hidden files, _schema.json
     * and _tiles) and a trailing "." are escaped the same way, so "_draft-x" => "~5fdraft-x" can never collide
     * with "draft-x". Over-long names are shortened to a prefix plus the SHA-1 of the full name.
     * Returns '' only for the empty string.
     */
    public function encodeSegment(string $name): string
    {
        if ($name === '') {
            return '';
        }

        $encoded = (string) preg_replace_callback(
            '/[^A-Za-z0-9._-]/',
            static fn(array $m): string => sprintf('~%02x', ord($m[0])),
            $name,
        );

        if ($encoded[0] === '.' || $encoded[0] === '_') {
            $encoded = sprintf('~%02x', ord($encoded[0])) . substr($encoded, 1);
        }
        if (str_ends_with($encoded, '.')) {
            $encoded = substr($encoded, 0, -1) . '~2e';
        }

        if (strlen($encoded) > self::MAX_SEGMENT_BYTES) {
            // "~~" never occurs in a regular encoding ("~" is always followed by two hex digits)
            $encoded = substr($encoded, 0, self::MAX_SEGMENT_BYTES - 42) . '~~' . sha1($name);
        }

        return $encoded;
    }

    /**
     * Inverse of {@see self::encodeSegment()}. Returns null for a segment that is not a canonical encoding
     * (hand-made directory, shortened over-long name).
     */
    #[NoDiscard]
    public function decodeSegment(string $segment): ?string
    {
        if ($segment === '' || preg_match('/^(?:[A-Za-z0-9._-]|~[0-9a-f]{2})+$/', $segment) !== 1) {
            return null;
        }

        $decoded = (string) preg_replace_callback(
            '/~([0-9a-f]{2})/',
            static function (array $m): string {
                $byte = hex2bin($m[1]);

                return $byte === false ? '' : $byte;
            },
            $segment,
        );

        return $this->encodeSegment($decoded) === $segment ? $decoded : null;
    }

    public function saveSchema(TemplateSchema $schema): string
    {
        $tplDir = $this->ensureTemplateDirectory($schema->name);
        $schemaPath = $tplDir . DIRECTORY_SEPARATOR . '_schema.json';
        $this->atomicWrite($schemaPath, $this->encodeJson($schema->toArray()) . "\n");

        return $schemaPath;
    }

    /**
     * Returns null when the template has no schema file or the file cannot be parsed.
     */
    #[NoDiscard]
    public function loadSchema(string $templateName): ?TemplateSchema
    {
        $safeTpl = $this->encodeSegment($templateName);
        if ($safeTpl === '') {
            return null;
        }

        $path = $this->pathGuard->confine($this->contentRoot, $safeTpl . '/_schema.json', true);
        if ($path === null || !is_file($path)) {
            return null;
        }

        try {
            return TemplateSchema::fromArray($this->readJsonObject($path));
        } catch (RuntimeException) {
            return null;
        }
    }

    /**
     * Persists page.json and extracts large/markup fields into fields/<name>.{html|md|css}.
     */
    public function savePage(PageRecord $page, ?TemplateSchema $schema = null): string
    {
        $safeSlug = $this->encodeSegment($page->slug);
        if ($safeSlug === '') {
            throw new InvalidArgumentException('Invalid page slug.');
        }

        $tplDir = $this->ensureTemplateDirectory($page->templateName);
        $pageDir = $tplDir . DIRECTORY_SEPARATOR . $safeSlug;
        $this->ensureDirectory($pageDir, 'Unable to create page directory.');

        $inlineFields = [];
        $extractedRefs = [];
        $fieldsDir = $pageDir . DIRECTORY_SEPARATOR . 'fields';
        $activeExtractedFiles = [];

        foreach ($page->fields as $fieldName => $fieldValue) {
            $safeField = $this->encodeSegment($fieldName);
            if ($safeField === '') {
                continue;
            }

            $fieldDef = $schema?->getField($fieldName);
            $definedExt = $fieldDef?->storageExtension;
            $ext = $definedExt ?? $this->inferExtension($fieldName, $fieldValue);

            if ($ext !== null && is_string($fieldValue)) {
                $this->ensureDirectory($fieldsDir, 'Unable to create fields directory.');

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
        $this->atomicWrite($pageJsonPath, $this->encodeJson($recordData) . "\n");

        return $pageJsonPath;
    }

    /**
     * Returns null when the page does not exist or its page.json cannot be parsed.
     */
    #[NoDiscard]
    public function loadPage(string $templateName, string $slug): ?PageRecord
    {
        $relative = $this->pageRelativeDirectory($templateName, $slug);

        return $relative === null ? null : $this->loadPageAt($relative);
    }

    /**
     * Loads the page stored in the given directory (relative to the content root, as returned by scanPages()).
     */
    #[NoDiscard]
    public function loadPageAt(string $relativeDirectory): ?PageRecord
    {
        $pageDir = $this->pathGuard->confine($this->contentRoot, $relativeDirectory, true);
        if ($pageDir === null || !is_file($pageDir . DIRECTORY_SEPARATOR . 'page.json')) {
            return null;
        }

        try {
            return $this->readPage($pageDir);
        } catch (RuntimeException) {
            return null;
        }
    }

    /**
     * Removes the directory of (template, slug). When $expectedId is given, a directory whose page.json
     * belongs to a different page id is left untouched. Returns true when a directory was removed.
     */
    public function deletePage(string $templateName, string $slug, ?int $expectedId = null): bool
    {
        $relative = $this->pageRelativeDirectory($templateName, $slug);
        if ($relative === null) {
            throw new InvalidArgumentException('Invalid template or slug for deletion.');
        }

        $pageDir = $this->pathGuard->confine($this->contentRoot, $relative, true);
        if ($pageDir === null || !is_dir($pageDir)) {
            return false;
        }

        if ($expectedId !== null) {
            $ownerId = $this->readPageId($pageDir);
            if ($ownerId !== null && $ownerId > 0 && $ownerId !== $expectedId) {
                return false;
            }
        }

        $this->removeDirRecursive($pageDir);
        clearstatcache(true, $pageDir);
        if (is_dir($pageDir)) {
            throw new RuntimeException('Unable to remove page directory ' . $relative);
        }

        return true;
    }

    /**
     * Captures the files savePage() manages for (template, slug) so a failed save can be undone.
     *
     * @return array{existed: bool, files: array<string, string>}
     */
    #[NoDiscard]
    public function snapshotPage(string $templateName, string $slug): array
    {
        $snapshot = ['existed' => false, 'files' => []];
        $relative = $this->pageRelativeDirectory($templateName, $slug);
        $pageDir = $relative === null ? null : $this->pathGuard->confine($this->contentRoot, $relative, true);
        if ($pageDir === null || !is_dir($pageDir)) {
            return $snapshot;
        }

        $snapshot['existed'] = true;
        foreach ($this->managedFiles($pageDir) as $relPath => $absPath) {
            $bytes = file_get_contents($absPath);
            if ($bytes !== false) {
                $snapshot['files'][$relPath] = $bytes;
            }
        }

        return $snapshot;
    }

    /**
     * Puts (template, slug) back into the state captured by snapshotPage().
     *
     * @param array{existed: bool, files: array<string, string>} $snapshot
     */
    public function restorePage(string $templateName, string $slug, array $snapshot): void
    {
        $relative = $this->pageRelativeDirectory($templateName, $slug);
        if ($relative === null) {
            return;
        }

        $pageDir = $this->contentRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
        if (!$snapshot['existed']) {
            $confined = $this->pathGuard->confine($this->contentRoot, $relative, true);
            if ($confined !== null && is_dir($confined)) {
                $this->removeDirRecursive($confined);
            }

            return;
        }

        if (is_dir($pageDir)) {
            foreach ($this->managedFiles($pageDir) as $relPath => $absPath) {
                if (!isset($snapshot['files'][$relPath])) {
                    @unlink($absPath);
                }
            }
        }

        foreach ($snapshot['files'] as $relPath => $bytes) {
            $target = $pageDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relPath);
            $this->ensureDirectory(dirname($target), 'Unable to restore page directory.');
            $this->atomicWrite($target, $bytes);
        }
    }

    /**
     * @param array<string, mixed> $tileData
     */
    public function saveTile(string $tileSlug, array $tileData): string
    {
        $safeTile = $this->encodeSegment($tileSlug);
        if ($safeTile === '') {
            throw new InvalidArgumentException('Invalid tile slug.');
        }

        $tilesDir = $this->contentRoot . DIRECTORY_SEPARATOR . '_tiles';
        $this->ensureDirectory($tilesDir, 'Unable to create _tiles directory.');

        $tilePath = $tilesDir . DIRECTORY_SEPARATOR . $safeTile . '.json';
        $this->atomicWrite($tilePath, $this->encodeJson($tileData) . "\n");

        return $tilePath;
    }

    /**
     * Real template names found under the content root (taken from _schema.json / page.json).
     *
     * @return list<string>
     */
    #[NoDiscard]
    public function listTemplates(): array
    {
        $names = array_map(strval(...), array_keys($this->scanTemplates()));
        sort($names, SORT_NATURAL);

        return $names;
    }

    /**
     * Real page names (slugs) stored for a template, taken from each page.json.
     *
     * @return list<string>
     */
    #[NoDiscard]
    public function listPageSlugs(string $templateName): array
    {
        $slugs = [];
        foreach ($this->scanPages($templateName) as $entry) {
            if ($entry['valid']) {
                $slugs[$entry['slug']] = true;
            }
        }
        $slugs = array_map(strval(...), array_keys($slugs));
        sort($slugs, SORT_NATURAL);

        return $slugs;
    }

    /**
     * Maps every template found on disk to its schema and to the directories that hold it. The name comes
     * from _schema.json, else from a page.json inside the directory, else from decoding the directory name.
     * Unreadable files are reported in $warnings and skipped.
     *
     * @param list<string> $warnings
     * @param-out list<string> $warnings
     * @return array<string, array{schema: ?TemplateSchema, directories: list<string>}>
     */
    #[NoDiscard]
    public function scanTemplates(array &$warnings = []): array
    {
        $templates = [];
        foreach ($this->listDirectories($this->contentRoot) as $dirName) {
            $tplDir = $this->contentRoot . DIRECTORY_SEPARATOR . $dirName;
            $schema = null;
            $name = null;

            $schemaPath = $tplDir . DIRECTORY_SEPARATOR . '_schema.json';
            if (is_file($schemaPath)) {
                try {
                    $schema = TemplateSchema::fromArray($this->readJsonObject($schemaPath));
                    if ($schema->name !== '') {
                        $name = $schema->name;
                    } else {
                        $schema = null;
                        $warnings[] = sprintf('Skipped schema file %s/_schema.json: it has no template name.', $dirName);
                    }
                } catch (RuntimeException $e) {
                    $warnings[] = sprintf('Skipped invalid schema file %s/_schema.json: %s', $dirName, $e->getMessage());
                }
            }

            $pageDirs = $this->listDirectories($tplDir);
            if ($name === null) {
                foreach ($pageDirs as $pageDirName) {
                    $pageJson = $tplDir . DIRECTORY_SEPARATOR . $pageDirName . DIRECTORY_SEPARATOR . 'page.json';
                    if (!is_file($pageJson)) {
                        continue;
                    }
                    try {
                        $data = $this->readJsonObject($pageJson);
                    } catch (RuntimeException) {
                        continue;
                    }
                    if (is_string($data['template'] ?? null) && $data['template'] !== '') {
                        $name = $data['template'];
                        break;
                    }
                }
            }
            $name ??= $this->decodeSegment($dirName);

            if ($name === null) {
                if ($pageDirs !== [] || is_file($schemaPath)) {
                    $warnings[] = sprintf('Skipped directory %s: unable to determine its template name.', $dirName);
                }
                continue;
            }

            $templates[$name] ??= ['schema' => null, 'directories' => []];
            $isCanonical = $this->encodeSegment($name) === $dirName;
            if ($isCanonical) {
                array_unshift($templates[$name]['directories'], $dirName);
            } else {
                $templates[$name]['directories'][] = $dirName;
            }
            if ($schema instanceof TemplateSchema && ($isCanonical || $templates[$name]['schema'] === null)) {
                $templates[$name]['schema'] = $schema;
            }
        }

        return $templates;
    }

    /**
     * Lists the page directories of a template. "directory" is relative to the content root and can be passed
     * to loadPageAt() / fingerprintAt(). Entries with an unreadable page.json are reported in $warnings and
     * returned with valid=false (slug then is the decoded directory name) so callers can keep their index row.
     *
     * @param list<string> $warnings
     * @param list<string>|null $directories the template's directories as returned by scanTemplates(), when
     *                                       the caller has them already (saves a second scan of the root)
     * @param-out list<string> $warnings
     * @return list<array{directory: string, id: int, slug: string, mtime: int, canonical: bool, valid: bool}>
     */
    #[NoDiscard]
    public function scanPages(string $templateName, array &$warnings = [], ?array $directories = null): array
    {
        if ($directories === null) {
            $ignored = [];
            $directories = $this->scanTemplates($ignored)[$templateName]['directories'] ?? [];
        }
        $entries = [];

        foreach ($directories as $dirName) {
            if ($dirName === '' || str_contains($dirName, '/') || str_contains($dirName, '\\') || $dirName[0] === '.' || $dirName[0] === '_') {
                continue;
            }
            $tplDir = $this->contentRoot . DIRECTORY_SEPARATOR . $dirName;
            if (!is_dir($tplDir) || is_link($tplDir)) {
                continue;
            }
            foreach ($this->listDirectories($tplDir) as $pageDirName) {
                $relative = $dirName . '/' . $pageDirName;
                $pageJson = $tplDir . DIRECTORY_SEPARATOR . $pageDirName . DIRECTORY_SEPARATOR . 'page.json';
                if (!is_file($pageJson)) {
                    continue;
                }
                $mtime = filemtime($pageJson) ?: 0;

                try {
                    $data = $this->readJsonObject($pageJson);
                } catch (RuntimeException $e) {
                    $warnings[] = sprintf('Skipped invalid page file %s/page.json: %s', $relative, $e->getMessage());
                    $entries[] = [
                        'directory' => $relative,
                        'id' => 0,
                        'slug' => $this->decodeSegment($pageDirName) ?? $pageDirName,
                        'mtime' => $mtime,
                        'canonical' => false,
                        'valid' => false,
                    ];
                    continue;
                }

                $pageTemplate = is_string($data['template'] ?? null) ? $data['template'] : '';
                if ($pageTemplate !== '' && $pageTemplate !== $templateName) {
                    $warnings[] = sprintf(
                        'Skipped page file %s/page.json: it belongs to template "%s", not "%s".',
                        $relative,
                        $pageTemplate,
                        $templateName,
                    );
                    continue;
                }

                $slug = is_string($data['slug'] ?? null) ? $data['slug'] : '';
                if ($slug === '') {
                    $warnings[] = sprintf('Skipped page file %s/page.json: it has no slug.', $relative);
                    continue;
                }

                $entries[] = [
                    'directory' => $relative,
                    'id' => is_numeric($data['id'] ?? null) ? (int) $data['id'] : 0,
                    'slug' => $slug,
                    'mtime' => $mtime,
                    'canonical' => $this->encodeSegment($templateName) === $dirName && $this->encodeSegment($slug) === $pageDirName,
                    'valid' => true,
                ];
            }
        }

        return $entries;
    }

    /**
     * Removes every directory that holds the given template (schema, pages, extracted fields).
     */
    public function deleteTemplate(string $templateName): void
    {
        $ignored = [];
        $templates = $this->scanTemplates($ignored);
        $directories = $templates[$templateName]['directories'] ?? [];
        $canonical = $this->encodeSegment($templateName);
        if ($canonical !== '' && !in_array($canonical, $directories, true)) {
            $directories[] = $canonical;
        }

        foreach ($directories as $dirName) {
            $confined = $this->pathGuard->confine($this->contentRoot, $dirName, true);
            if ($confined !== null && is_dir($confined) && $confined !== $this->contentRoot) {
                $this->removeDirRecursive($confined);
            }
        }
    }

    /**
     * Removes all generated template directories (those holding a _schema.json or page.json files).
     * Other entries of the content root (_tiles, dot files, unrelated directories) are kept.
     * Returns the number of directories removed.
     */
    public function purgeTemplates(): int
    {
        $removed = 0;
        foreach ($this->listDirectories($this->contentRoot) as $dirName) {
            $tplDir = $this->contentRoot . DIRECTORY_SEPARATOR . $dirName;
            $generated = is_file($tplDir . DIRECTORY_SEPARATOR . '_schema.json');
            if (!$generated) {
                foreach ($this->listDirectories($tplDir) as $pageDirName) {
                    if (is_file($tplDir . DIRECTORY_SEPARATOR . $pageDirName . DIRECTORY_SEPARATOR . 'page.json')) {
                        $generated = true;
                        break;
                    }
                }
            }
            if ($generated) {
                $this->removeDirRecursive($tplDir);
                ++$removed;
            }
        }

        return $removed;
    }

    /**
     * Computes latest mtime and content SHA-256 hash over a page directory for Mtime/Hash sync detection.
     *
     * @return array{mtime: int, hash: string}|null
     */
    #[NoDiscard]
    public function computePageFingerprint(string $templateName, string $slug): ?array
    {
        $relative = $this->pageRelativeDirectory($templateName, $slug);

        return $relative === null ? null : $this->fingerprintAt($relative);
    }

    /**
     * @return array{mtime: int, hash: string}|null
     */
    #[NoDiscard]
    public function fingerprintAt(string $relativeDirectory): ?array
    {
        $pageDir = $this->pathGuard->confine($this->contentRoot, $relativeDirectory, true);
        if ($pageDir === null || !is_file($pageDir . DIRECTORY_SEPARATOR . 'page.json')) {
            return null;
        }

        $ctx = hash_init('sha256');
        $maxMtime = 0;
        foreach ($this->managedFiles($pageDir) as $relPath => $absPath) {
            $m = filemtime($absPath) ?: 0;
            if ($m > $maxMtime) {
                $maxMtime = $m;
            }
            $bytes = file_get_contents($absPath);
            hash_update($ctx, $relPath . ':' . ($bytes === false ? '' : $bytes));
        }

        return [
            'mtime' => $maxMtime,
            'hash' => hash_final($ctx),
        ];
    }

    /**
     * page.json first, then fields/* sorted by name; keyed by the path relative to the page directory.
     *
     * @return array<string, string>
     */
    private function managedFiles(string $pageDir): array
    {
        $files = [];
        $pageJson = $pageDir . DIRECTORY_SEPARATOR . 'page.json';
        if (is_file($pageJson)) {
            $files['page.json'] = $pageJson;
        }

        $fieldsDir = $pageDir . DIRECTORY_SEPARATOR . 'fields';
        if (is_dir($fieldsDir) && !is_link($fieldsDir)) {
            $entries = @scandir($fieldsDir) ?: [];
            sort($entries);
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $path = $fieldsDir . DIRECTORY_SEPARATOR . $entry;
                if (is_file($path) && !is_link($path)) {
                    $files['fields/' . $entry] = $path;
                }
            }
        }

        return $files;
    }

    private function pageRelativeDirectory(string $templateName, string $slug): ?string
    {
        $safeTpl = $this->encodeSegment($templateName);
        $safeSlug = $this->encodeSegment($slug);

        return $safeTpl === '' || $safeSlug === '' ? null : $safeTpl . '/' . $safeSlug;
    }

    /**
     * Sub-directories that can hold content: no dot/underscore entries, no symlinks.
     *
     * @return list<string>
     */
    private function listDirectories(string $dir): array
    {
        $entries = @scandir($dir) ?: [];
        $result = [];
        foreach ($entries as $entry) {
            if (str_starts_with($entry, '.') || str_starts_with($entry, '_')) {
                continue;
            }
            $full = $dir . DIRECTORY_SEPARATOR . $entry;
            if (is_dir($full) && !is_link($full)) {
                $result[] = $entry;
            }
        }
        sort($result, SORT_STRING);

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function readJsonObject(string $path): array
    {
        $raw = @file_get_contents($path);
        if ($raw === false) {
            throw new RuntimeException('file is not readable');
        }

        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException('invalid JSON (' . $e->getMessage() . ')', 0, $e);
        }

        if (!is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
            throw new RuntimeException('expected a JSON object');
        }

        $normalized = [];
        foreach ($decoded as $k => $v) {
            $normalized[(string) $k] = $v;
        }

        return $normalized;
    }

    private function readPage(string $pageDir): PageRecord
    {
        $decoded = $this->readJsonObject($pageDir . DIRECTORY_SEPARATOR . 'page.json');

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

        return PageRecord::fromArray($decoded);
    }

    /**
     * Page id recorded in a directory's page.json; null when the file is missing or unreadable.
     */
    private function readPageId(string $pageDir): ?int
    {
        $pageJson = $pageDir . DIRECTORY_SEPARATOR . 'page.json';
        if (!is_file($pageJson)) {
            return null;
        }

        try {
            $data = $this->readJsonObject($pageJson);
        } catch (RuntimeException) {
            return null;
        }

        return is_numeric($data['id'] ?? null) ? (int) $data['id'] : null;
    }

    /**
     * Invalid UTF-8 is substituted (U+FFFD) and unencodable values become null instead of failing the save:
     * the legacy tables accept such content, so the projection has to as well.
     *
     * @param array<string, mixed> $data
     */
    private function encodeJson(array $data): string
    {
        $json = json_encode($data, self::JSON_WRITE_FLAGS);
        if ($json === false) {
            throw new RuntimeException('Unable to encode JSON: ' . json_last_error_msg());
        }

        return $json;
    }

    private function ensureTemplateDirectory(string $templateName): string
    {
        $safeTpl = $this->encodeSegment($templateName);
        if ($safeTpl === '') {
            throw new InvalidArgumentException('Invalid template name.');
        }

        $tplDir = $this->contentRoot . DIRECTORY_SEPARATOR . $safeTpl;
        $this->ensureDirectory($tplDir, 'Unable to create template content directory.');

        return $tplDir;
    }

    /**
     * Directories are requested 0770 and files 0660; the process umask narrows that (0750/0640 with the
     * usual 022), so a CLI user and the web server user can share content/ through a common group.
     */
    private function ensureDirectory(string $dir, string $errorMessage): void
    {
        if (!is_dir($dir) && !@mkdir($dir, 0o770, true) && !is_dir($dir)) {
            throw new RuntimeException($errorMessage);
        }
    }

    private function atomicWrite(string $targetPath, string $contents): void
    {
        $dir = dirname($targetPath);
        $tmp = @tempnam($dir, 'cwc_');
        if ($tmp === false || dirname($tmp) !== $dir) {
            if (is_string($tmp)) {
                @unlink($tmp); // tempnam() fell back to the system temp dir: rename() would not be atomic
            }
            throw new RuntimeException('Unable to create temporary file in ' . $dir);
        }

        $handle = @fopen($tmp, 'wb');
        if ($handle === false) {
            @unlink($tmp);
            throw new RuntimeException('Unable to write temporary file.');
        }

        $length = strlen($contents);
        $written = 0;
        while ($written < $length) {
            $chunk = fwrite($handle, substr($contents, $written, 1 << 20));
            if ($chunk === false || $chunk === 0) {
                fclose($handle);
                @unlink($tmp);
                throw new RuntimeException('Unable to write temporary file.');
            }
            $written += $chunk;
        }

        // Flush to stable storage before the rename, so a crash cannot leave an empty file under the final name.
        $flushed = fflush($handle);
        @fsync($handle);
        fclose($handle);
        if (!$flushed) {
            @unlink($tmp);
            throw new RuntimeException('Unable to write temporary file.');
        }

        @chmod($tmp, 0o660 & ~umask());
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
