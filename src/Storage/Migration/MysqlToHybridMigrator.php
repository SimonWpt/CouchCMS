<?php

declare(strict_types=1);

namespace CouchCMS\Storage\Migration;

use CouchCMS\Domain\AccessLevel;
use CouchCMS\Domain\FieldDefinition;
use CouchCMS\Domain\FieldType;
use CouchCMS\Domain\PageRecord;
use CouchCMS\Domain\PageStatus;
use CouchCMS\Domain\TemplateSchema;
use CouchCMS\Storage\Filesystem\ContentSyncService;
use CouchCMS\Storage\Sqlite\LegacyDatabaseBridge;
use NoDiscard;
use PDO;

/**
 * Migrates legacy CouchCMS MySQL/MariaDB databases into hybrid Filesystem (content/) + SQLite WAL storage.
 */
final readonly class MysqlToHybridMigrator
{
    public function __construct(
        private LegacyDatabaseBridge $sqliteBridge,
        private ContentSyncService $syncService,
    ) {}

    /**
     * @return array{templates: int, pages: int, users: int, comments: int, relations: int}
     */
    #[NoDiscard]
    public function migrateFromPdo(PDO $sourceMysql, string $prefix = ''): array
    {
        $this->sqliteBridge->installLegacySchema($prefix);
        $targetPdo = $this->sqliteBridge->connection()->pdo();

        $tableCopies = [
            'couch_templates',
            'couch_fields',
            'couch_folders',
            'couch_pages',
            'couch_data_text',
            'couch_data_numeric',
            'couch_fulltext',
            'couch_users',
            'couch_levels',
            'couch_settings',
            'couch_comments',
            'couch_relations',
            'couch_attachments',
            'couch_sub_templates',
        ];

        $this->sqliteBridge->connection()->transaction(static function (PDO $dest) use ($sourceMysql, $prefix, $tableCopies): void {
            foreach ($tableCopies as $baseTable) {
                $tbl = $prefix . $baseTable;
                $check = $sourceMysql->query('SELECT 1 FROM `' . str_replace('`', '``', $tbl) . '` LIMIT 1');
                if ($check === false) {
                    continue;
                }

                $dest->exec('DELETE FROM `' . str_replace('`', '``', $tbl) . '`');
                $rowsStmt = $sourceMysql->query('SELECT * FROM `' . str_replace('`', '``', $tbl) . '`');
                if ($rowsStmt === false) {
                    continue;
                }

                while (($row = $rowsStmt->fetch(PDO::FETCH_ASSOC)) !== false) {
                    if (!is_array($row) || $row === []) {
                        continue;
                    }
                    $cols = array_keys($row);
                    $quotedCols = array_map(static fn(string $c): string => '`' . str_replace('`', '``', $c) . '`', $cols);
                    $placeholders = array_fill(0, count($cols), '?');
                    $insert = $dest->prepare(
                        'INSERT INTO `' . str_replace('`', '``', $tbl) . '` (' . implode(', ', $quotedCols) . ') VALUES (' . implode(', ', $placeholders) . ')',
                    );
                    $insert->execute(array_values($row));
                }
            }
        });

        // Build content/ schemas, pages, and hybrid SQLite FTS5/index projections
        $tplStmt = $targetPdo->query("SELECT * FROM `{$prefix}couch_templates` WHERE deleted = 0");
        $tplRows = $tplStmt !== false ? $tplStmt->fetchAll(PDO::FETCH_ASSOC) : [];

        $tplCount = 0;
        $pageCount = 0;

        foreach ($tplRows as $tplRow) {
            if (!is_array($tplRow)) {
                continue;
            }
            $tplId = is_numeric($tplRow['id'] ?? null) ? (int) $tplRow['id'] : 0;
            $tplName = is_string($tplRow['name'] ?? null) ? $tplRow['name'] : '';
            if ($tplId <= 0 || $tplName === '') {
                continue;
            }

            $fieldStmt = $targetPdo->prepare("SELECT * FROM `{$prefix}couch_fields` WHERE template_id = :tid AND deleted = 0 ORDER BY k_order ASC");
            $fieldStmt->execute([':tid' => $tplId]);
            $fieldRows = $fieldStmt->fetchAll(PDO::FETCH_ASSOC);

            $fieldDefs = [];
            $fieldMapById = [];
            foreach ($fieldRows as $fr) {
                if (!is_array($fr)) {
                    continue;
                }
                $fid = is_numeric($fr['id'] ?? null) ? (int) $fr['id'] : 0;
                $fname = is_string($fr['name'] ?? null) ? $fr['name'] : '';
                if ($fid <= 0 || $fname === '') {
                    continue;
                }
                $fieldMapById[$fid] = $fname;
                $rawType = is_string($fr['k_type'] ?? null) ? strtolower($fr['k_type']) : 'text';
                $fieldDefs[] = new FieldDefinition(
                    name: $fname,
                    type: FieldType::tryFrom($rawType) ?? FieldType::Text,
                    label: is_string($fr['label'] ?? null) ? $fr['label'] : '',
                    searchType: is_string($fr['search_type'] ?? null) ? $fr['search_type'] : 'text',
                    order: is_numeric($fr['k_order'] ?? null) ? (int) $fr['k_order'] : 0,
                    required: (bool) ($fr['required'] ?? 0),
                );
            }

            $schema = new TemplateSchema(
                name: $tplName,
                title: is_string($tplRow['title'] ?? null) ? $tplRow['title'] : '',
                description: is_string($tplRow['description'] ?? null) ? $tplRow['description'] : '',
                clonable: (bool) ($tplRow['clonable'] ?? 0),
                commentable: (bool) ($tplRow['comments'] ?? 0),
                dynamicFolders: (bool) ($tplRow['dynamic_folders'] ?? 0),
                nestedPages: (bool) ($tplRow['nested_pages'] ?? 0),
                gallery: (bool) ($tplRow['gallery'] ?? 0),
                hasGlobals: (bool) ($tplRow['has_globals'] ?? 0),
                accessLevel: AccessLevel::fromRaw(is_numeric($tplRow['access_level'] ?? null) ? (int) $tplRow['access_level'] : 0),
                order: is_numeric($tplRow['k_order'] ?? null) ? (int) $tplRow['k_order'] : 0,
                fields: $fieldDefs,
            );
            $this->syncService->saveSchema($schema);
            ++$tplCount;

            $pageStmt = $targetPdo->prepare("SELECT * FROM `{$prefix}couch_pages` WHERE template_id = :tid");
            $pageStmt->execute([':tid' => $tplId]);
            while (($pRow = $pageStmt->fetch(PDO::FETCH_ASSOC)) !== false) {
                if (!is_array($pRow)) {
                    continue;
                }
                $pid = is_numeric($pRow['id'] ?? null) ? (int) $pRow['id'] : 0;
                $slug = is_string($pRow['page_name'] ?? null) && $pRow['page_name'] !== ''
                    ? $pRow['page_name']
                    : ('page-' . $pid);

                $fields = [];
                $txtStmt = $targetPdo->prepare("SELECT field_id, value FROM `{$prefix}couch_data_text` WHERE page_id = :pid");
                $txtStmt->execute([':pid' => $pid]);
                while (($tr = $txtStmt->fetch(PDO::FETCH_ASSOC)) !== false) {
                    if (is_array($tr) && isset($tr['field_id']) && is_numeric($tr['field_id'])) {
                        $fname = $fieldMapById[(int) $tr['field_id']] ?? null;
                        if ($fname !== null) {
                            $fields[$fname] = $tr['value'] ?? '';
                        }
                    }
                }

                $numStmt = $targetPdo->prepare("SELECT field_id, value FROM `{$prefix}couch_data_numeric` WHERE page_id = :pid");
                $numStmt->execute([':pid' => $pid]);
                while (($nr = $numStmt->fetch(PDO::FETCH_ASSOC)) !== false) {
                    if (is_array($nr) && isset($nr['field_id']) && is_numeric($nr['field_id'])) {
                        $fname = $fieldMapById[(int) $nr['field_id']] ?? null;
                        if ($fname !== null) {
                            $fields[$fname] = $nr['value'] ?? 0;
                        }
                    }
                }

                $publishDate = is_string($pRow['publish_date'] ?? null) ? $pRow['publish_date'] : null;

                $page = new PageRecord(
                    id: $pid,
                    templateName: $tplName,
                    slug: $slug,
                    title: is_string($pRow['page_title'] ?? null) ? $pRow['page_title'] : $slug,
                    status: PageStatus::fromLegacyPage(is_numeric($pRow['status'] ?? null) ? (int) $pRow['status'] : 0, $publishDate),
                    accessLevel: AccessLevel::fromRaw(is_numeric($pRow['access_level'] ?? null) ? (int) $pRow['access_level'] : 0),
                    publishDate: $publishDate,
                    modificationDate: is_string($pRow['modification_date'] ?? null) ? $pRow['modification_date'] : null,
                    isMaster: (bool) ($pRow['is_master'] ?? 0),
                    commentsCount: is_numeric($pRow['comments_count'] ?? null) ? (int) $pRow['comments_count'] : 0,
                    commentsOpen: (bool) ($pRow['comments_open'] ?? 1),
                    parentId: is_numeric($pRow['parent_id'] ?? null) ? (int) $pRow['parent_id'] : 0,
                    fields: $fields,
                );
                $this->syncService->savePage($page, $schema);
                ++$pageCount;
            }
        }

        $uStmt = $targetPdo->query("SELECT COUNT(*) FROM `{$prefix}couch_users`");
        $cStmt = $targetPdo->query("SELECT COUNT(*) FROM `{$prefix}couch_comments`");
        $rStmt = $targetPdo->query("SELECT COUNT(*) FROM `{$prefix}couch_relations`");
        $userCount = $uStmt !== false ? (int) $uStmt->fetchColumn() : 0;
        $commentCount = $cStmt !== false ? (int) $cStmt->fetchColumn() : 0;
        $relCount = $rStmt !== false ? (int) $rStmt->fetchColumn() : 0;

        return [
            'templates' => $tplCount,
            'pages' => $pageCount,
            'users' => $userCount,
            'comments' => $commentCount,
            'relations' => $relCount,
        ];
    }
}
