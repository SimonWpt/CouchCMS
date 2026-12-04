<?php

declare(strict_types=1);

namespace CouchCMS\Storage\Filesystem;

use CouchCMS\Domain\PageRecord;
use CouchCMS\Domain\TemplateSchema;
use CouchCMS\Storage\Sqlite\SqliteIndexRepository;
use NoDiscard;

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
                accessLevel: $page->accessLevel,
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

        $this->fileStore->savePage($persisted, $resolvedSchema);
        $fp = $this->fileStore->computePageFingerprint($persisted->templateName, $persisted->slug);

        $this->indexRepository->upsertPage(
            $persisted,
            $resolvedSchema,
            $fp['mtime'] ?? time(),
            $fp['hash'] ?? '',
        );

        return $persisted;
    }

    public function deletePage(string $templateName, string $slug): void
    {
        $this->indexRepository->deletePageByKey($templateName, $slug);
        $this->fileStore->deletePage($templateName, $slug);
    }

    /**
     * @return array{indexed: int, unchanged: int, deleted: int}
     */
    #[NoDiscard]
    public function syncTemplate(string $templateName): array
    {
        $schema = $this->fileStore->loadSchema($templateName);
        if ($schema instanceof TemplateSchema) {
            $schemaJson = json_encode($schema->toArray(), JSON_THROW_ON_ERROR);
            $this->indexRepository->upsertSchemaMeta($schema, hash('sha256', $schemaJson));
        }

        $diskSlugs = $this->fileStore->listPageSlugs($templateName);
        $indexedMap = $this->indexRepository->findIndexedFingerprints($templateName);

        $indexed = 0;
        $unchanged = 0;
        $deleted = 0;
        $seen = [];

        foreach ($diskSlugs as $slug) {
            $seen[$slug] = true;
            $fp = $this->fileStore->computePageFingerprint($templateName, $slug);
            if ($fp === null) {
                continue;
            }

            $prev = $indexedMap[$slug] ?? null;
            if ($prev !== null && $prev['hash'] === $fp['hash']) {
                ++$unchanged;
                continue;
            }

            $page = $this->fileStore->loadPage($templateName, $slug);
            if ($page instanceof PageRecord) {
                $this->indexRepository->upsertPage($page, $schema, $fp['mtime'], $fp['hash']);
                ++$indexed;
            }
        }

        foreach (array_keys($indexedMap) as $existingSlug) {
            if (!isset($seen[$existingSlug])) {
                $this->indexRepository->deletePageByKey($templateName, $existingSlug);
                ++$deleted;
            }
        }

        return [
            'indexed' => $indexed,
            'unchanged' => $unchanged,
            'deleted' => $deleted,
        ];
    }

    /**
     * @return array{indexed: int, unchanged: int, deleted: int}
     */
    #[NoDiscard]
    public function syncAll(): array
    {
        $totals = ['indexed' => 0, 'unchanged' => 0, 'deleted' => 0];
        foreach ($this->fileStore->listTemplates() as $templateName) {
            $stats = $this->syncTemplate($templateName);
            $totals['indexed'] += $stats['indexed'];
            $totals['unchanged'] += $stats['unchanged'];
            $totals['deleted'] += $stats['deleted'];
        }

        return $totals;
    }
}
