<?php

declare(strict_types=1);

namespace CouchCMS\Storage\Filesystem;

use CouchCMS\Domain\PageRecord;
use CouchCMS\Domain\TemplateSchema;
use CouchCMS\Storage\Sqlite\SqliteIndexRepository;
use NoDiscard;
use Throwable;

/**
 * Coordinates atomic writes and Mtime/SHA-256 synchronization between content/ and SQLite indexes.
 */
final readonly class ContentSyncService
{
    public function __construct(
        private ContentFileStore $fileStore,
        private SqliteIndexRepository $indexRepository,
    ) {}

    public function saveSchema(TemplateSchema $schema): void
    {
        $path = $this->fileStore->saveSchema($schema);
        $raw = file_get_contents($path);
        $hash = hash('sha256', $raw === false ? '' : $raw);
        $this->indexRepository->upsertSchemaMeta($schema, $hash);
    }

    /**
     * Writes the page files and then the index rows. If anything fails, the files are put back the way they
     * were (the index write is atomic by itself), so content/ and the index never disagree about a page that
     * could not be saved. A page that was stored under another name or template before (rename, move) has
     * its old directory removed.
     */
    public function savePage(PageRecord $page, ?TemplateSchema $schema = null): PageRecord
    {
        $resolvedSchema = $schema ?? $this->fileStore->loadSchema($page->templateName);
        $persisted = $page->id > 0
            ? $page
            : new PageRecord(
                id: $this->indexRepository->nextPageId(),
                templateName: $page->templateName,
                slug: $page->slug,
                title: $page->title,
                status: $page->status,
                accessLevel: $page->requiredLevel,
                folderPath: $page->folderPath,
                publishDate: $page->publishDate,
                modificationDate: $page->modificationDate,
                isMaster: $page->isMaster,
                commentsCount: $page->commentsCount,
                commentsOpen: $page->commentsOpen,
                parentId: $page->parentId,
                fields: $page->fields,
                meta: $page->meta,
            );

        $previous = $this->indexRepository->findPageLocationById($persisted->id);
        $snapshot = $this->fileStore->snapshotPage($persisted->templateName, $persisted->slug);

        try {
            $this->fileStore->savePage($persisted, $resolvedSchema);
            $fp = $this->fileStore->computePageFingerprint($persisted->templateName, $persisted->slug);

            $this->indexRepository->upsertPage(
                $persisted,
                $resolvedSchema,
                $fp['mtime'] ?? time(),
                $fp['hash'] ?? '',
            );
        } catch (Throwable $failure) {
            try {
                $this->fileStore->restorePage($persisted->templateName, $persisted->slug, $snapshot);
            } catch (Throwable) {
                // keep the original failure; index:sync / content:rebuild repair what could not be restored
            }

            throw $failure;
        }

        if (
            $previous !== null
            && ($previous['template'] !== $persisted->templateName || $previous['slug'] !== $persisted->slug)
        ) {
            // only a directory whose page.json still carries this id is removed
            $this->fileStore->deletePage($previous['template'], $previous['slug'], $persisted->id);
        }

        return $persisted;
    }

    /**
     * Removes a page from the index and from content/. With $pageId, only rows and directories that belong
     * to that id are touched (also the ones the index knows under an older name), so deleting one page can
     * never take another page's files with it.
     */
    public function deletePage(string $templateName, string $slug, ?int $pageId = null): void
    {
        $previous = $pageId !== null ? $this->indexRepository->findPageLocationById($pageId) : null;

        if ($pageId !== null) {
            $this->indexRepository->deletePageById($pageId);
        }
        $this->indexRepository->deletePageByKey($templateName, $slug, $pageId);

        $this->fileStore->deletePage($templateName, $slug, $pageId);
        if (
            $pageId !== null
            && $previous !== null
            && ($previous['template'] !== $templateName || $previous['slug'] !== $slug)
        ) {
            $this->fileStore->deletePage($previous['template'], $previous['slug'], $pageId);
        }
    }

    /**
     * Removes one template (schema, pages, index rows) from the projection.
     */
    public function purgeTemplate(string $templateName): void
    {
        $this->indexRepository->deleteTemplate($templateName);
        $this->fileStore->deleteTemplate($templateName);
    }

    /**
     * Empties the whole projection: every generated template directory under content/ and all index rows.
     */
    public function purgeProjection(): void
    {
        $this->indexRepository->purge();
        $this->fileStore->purgeTemplates();
    }

    /**
     * @return array{indexed: int, unchanged: int, deleted: int, warnings: list<string>}
     */
    #[NoDiscard]
    public function syncTemplate(string $templateName): array
    {
        $warnings = [];
        $info = $this->fileStore->scanTemplates($warnings)[$templateName] ?? ['schema' => null, 'directories' => []];

        return $this->syncScannedTemplate($templateName, $info['schema'], $info['directories'], $warnings);
    }

    /**
     * Brings the index in line with content/. Files that cannot be read are skipped and reported in
     * "warnings"; they never stop the remaining templates and pages from being synchronized.
     *
     * @return array{indexed: int, unchanged: int, deleted: int, warnings: list<string>}
     */
    #[NoDiscard]
    public function syncAll(): array
    {
        $totals = ['indexed' => 0, 'unchanged' => 0, 'deleted' => 0, 'warnings' => []];
        $warnings = [];
        $templates = $this->fileStore->scanTemplates($warnings);
        $totals['warnings'] = $warnings;

        foreach ($templates as $templateName => $info) {
            $templateName = (string) $templateName;
            try {
                $stats = $this->syncScannedTemplate($templateName, $info['schema'], $info['directories']);
            } catch (Throwable $e) {
                $totals['warnings'][] = sprintf('Template "%s" could not be synchronized: %s', $templateName, $e->getMessage());
                continue;
            }
            $totals['indexed'] += $stats['indexed'];
            $totals['unchanged'] += $stats['unchanged'];
            $totals['deleted'] += $stats['deleted'];
            $totals['warnings'] = array_merge($totals['warnings'], $stats['warnings']);
        }

        // templates whose directory is gone altogether
        foreach ($this->indexRepository->listIndexedTemplates() as $indexedTemplate) {
            if (!isset($templates[$indexedTemplate])) {
                $totals['deleted'] += $this->indexRepository->deleteTemplate($indexedTemplate);
            }
        }

        return $totals;
    }

    /**
     * @param list<string> $directories
     * @param list<string> $warnings
     * @return array{indexed: int, unchanged: int, deleted: int, warnings: list<string>}
     */
    private function syncScannedTemplate(string $templateName, ?TemplateSchema $schema, array $directories, array $warnings = []): array
    {
        if ($schema instanceof TemplateSchema) {
            $schemaJson = json_encode($schema->toArray(), JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
            $this->indexRepository->upsertSchemaMeta($schema, hash('sha256', (string) $schemaJson));
        }

        $entries = $this->fileStore->scanPages($templateName, $warnings, $directories);
        $indexedMap = $this->indexRepository->findIndexedFingerprints($templateName);

        $indexed = 0;
        $unchanged = 0;
        $deleted = 0;
        $seen = [];

        foreach ($this->resolveDuplicates($entries, $warnings) as $entry) {
            $slug = $entry['slug'];
            $seen[$slug] = true;
            if (!$entry['valid']) {
                continue; // unreadable: reported by the scan; the last known index row is kept
            }

            $fp = $this->fileStore->fingerprintAt($entry['directory']);
            if ($fp === null) {
                continue;
            }

            $prev = $indexedMap[$slug] ?? null;
            if ($prev !== null && $prev['hash'] === $fp['hash'] && $prev['id'] === $entry['id']) {
                ++$unchanged;
                continue;
            }

            $page = $this->fileStore->loadPageAt($entry['directory']);
            if (!$page instanceof PageRecord) {
                $warnings[] = sprintf('Skipped page file %s/page.json: it could not be loaded.', $entry['directory']);
                continue;
            }

            try {
                $this->indexRepository->upsertPage($page, $schema, $fp['mtime'], $fp['hash']);
                ++$indexed;
            } catch (Throwable $e) {
                $warnings[] = sprintf('Page %s could not be indexed: %s', $entry['directory'], $e->getMessage());
            }
        }

        foreach ($indexedMap as $existingSlug => $row) {
            $existingSlug = (string) $existingSlug;
            if (isset($seen[$existingSlug])) {
                continue;
            }
            // an upsert above may have moved this id to another slug already; then nothing is left to delete
            $current = $this->indexRepository->findPageLocationById($row['id']);
            if ($current !== null && $current['template'] === $templateName && $current['slug'] === $existingSlug) {
                $this->indexRepository->deletePageById($row['id']);
                ++$deleted;
            }
        }

        return [
            'indexed' => $indexed,
            'unchanged' => $unchanged,
            'deleted' => $deleted,
            'warnings' => $warnings,
        ];
    }

    /**
     * A page id and a slug may each be claimed by one directory only. When several directories claim the
     * same one (left-overs of a rename, hand-copied directories, pages without an id) the canonical
     * directory wins, then the most recently written one; the others are reported and ignored, which keeps
     * repeated syncs stable instead of flipping the index row between them.
     *
     * @param list<array{directory: string, id: int, slug: string, mtime: int, canonical: bool, valid: bool}> $entries
     * @param list<string> $warnings
     * @param-out list<string> $warnings
     * @return list<array{directory: string, id: int, slug: string, mtime: int, canonical: bool, valid: bool}>
     */
    private function resolveDuplicates(array $entries, array &$warnings): array
    {
        usort($entries, static fn(array $a, array $b): int => [$b['valid'], $b['canonical'], $b['mtime'], $a['directory']]
            <=> [$a['valid'], $a['canonical'], $a['mtime'], $b['directory']]);

        $winners = [];
        $idOwner = [];
        $slugOwner = [];

        foreach ($entries as $entry) {
            if (!$entry['valid']) {
                if (!isset($slugOwner[$entry['slug']])) {
                    $winners[] = $entry;
                }
                continue;
            }

            if ($entry['id'] <= 0) {
                $warnings[] = sprintf('Skipped page file %s/page.json: it has no page id.', $entry['directory']);
                continue;
            }

            if (isset($idOwner[$entry['id']])) {
                $warnings[] = sprintf(
                    'Ignored stale directory %s: page id %d is already provided by %s.',
                    $entry['directory'],
                    $entry['id'],
                    $idOwner[$entry['id']],
                );
                continue;
            }

            if (isset($slugOwner[$entry['slug']])) {
                $warnings[] = sprintf(
                    'Ignored directory %s: slug "%s" is already provided by %s.',
                    $entry['directory'],
                    $entry['slug'],
                    $slugOwner[$entry['slug']],
                );
                continue;
            }

            $idOwner[$entry['id']] = $entry['directory'];
            $slugOwner[$entry['slug']] = $entry['directory'];
            $winners[] = $entry;
        }

        return $winners;
    }
}
