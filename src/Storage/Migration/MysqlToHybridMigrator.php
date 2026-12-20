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
use InvalidArgumentException;
use NoDiscard;
use PDO;
use PDOException;
use PDOStatement;
use RuntimeException;
use Throwable;

/**
 * Migrates legacy CouchCMS MySQL/MariaDB databases into hybrid Filesystem (content/) + SQLite WAL storage,
 * and rebuilds the content/ + index projection from the legacy couch_* tables inside SQLite.
 */
final readonly class MysqlToHybridMigrator
{
    /**
     * Oldest upstream (MySQL) release that can be migrated directly. From 2.2 on upstream changed nothing
     * but the schema (2.2.1: a wider column, 2.4: the sub-templates table and two indexes), all of which
     * the SQLite schema already has. The data conversions of the releases before that are not part of
     * this code base, so an older database has to be upgraded with upstream CouchCMS first.
     */
    public const string MIN_SOURCE_VERSION = '2.2';

    /** Last upstream release: what an older site has to be brought to before it can be migrated. */
    public const string LAST_UPSTREAM_VERSION = '2.4';

    /**
     * Tables without which a source is not a usable CouchCMS database.
     *
     * @var list<string>
     */
    public const array REQUIRED_TABLES = [
        'couch_templates',
        'couch_fields',
        'couch_pages',
        'couch_data_text',
        'couch_data_numeric',
        'couch_users',
        'couch_settings',
    ];

    /**
     * Tables that older or trimmed-down installations legitimately lack.
     *
     * @var list<string>
     */
    public const array OPTIONAL_TABLES = [
        'couch_folders',
        'couch_fulltext',
        'couch_levels',
        'couch_comments',
        'couch_relations',
        'couch_attachments',
        'couch_sub_templates',
    ];

    private const int PAGE_BATCH = 200;

    public function __construct(
        private LegacyDatabaseBridge $sqliteBridge,
        private ContentSyncService $syncService,
    ) {}

    /**
     * All legacy tables (unprefixed) that make up a site: the migration copies exactly these.
     *
     * @return list<string>
     */
    public static function legacyTables(): array
    {
        return [...self::REQUIRED_TABLES, ...self::OPTIONAL_TABLES];
    }

    /**
     * Copies the legacy tables of $source into the SQLite target and regenerates content/ and the index.
     *
     * The table copy is one transaction: it either replaces the target tables completely or not at all.
     * The projection phase that follows is idempotent; if it is interrupted, run it again with
     * {@see self::rebuildProjection()} (CLI: content:rebuild).
     *
     * @param string $prefix table prefix in the source database
     * @param bool $force overwrite a target that already contains users or pages
     * @param string|null $targetPrefix table prefix in the SQLite target (defaults to $prefix)
     * @return array{templates: int, pages: int, users: int, comments: int, relations: int, warnings: list<string>}
     */
    #[NoDiscard]
    public function migrateFromPdo(PDO $source, string $prefix = '', bool $force = false, ?string $targetPrefix = null): array
    {
        $targetPrefix ??= $prefix;
        self::assertPrefix($prefix);
        self::assertPrefix($targetPrefix);

        $driver = $source->getAttribute(PDO::ATTR_DRIVER_NAME);
        $driver = is_string($driver) ? strtolower($driver) : '';
        $warnings = [];

        // 1. Inspect the source before anything is touched.
        $present = [];
        foreach (self::legacyTables() as $baseTable) {
            if ($this->sourceTableExists($source, $driver, $prefix . $baseTable)) {
                $present[] = $baseTable;
            } elseif (in_array($baseTable, self::REQUIRED_TABLES, true)) {
                throw new RuntimeException(sprintf(
                    'Source table "%s" does not exist. Is this a CouchCMS database, and is the table prefix "%s" correct?',
                    $prefix . $baseTable,
                    $prefix,
                ));
            } else {
                $warnings[] = sprintf('Source table "%s" does not exist; skipped.', $prefix . $baseTable);
            }
        }
        $this->assertSourceVersion($source, $prefix);
        $this->assertUniqueFieldNames($source, $prefix);

        // 2. Refuse to overwrite an installation that is in use.
        $this->sqliteBridge->installLegacySchema($targetPrefix);
        $connection = $this->sqliteBridge->connection();
        $targetPdo = $connection->pdo();
        if (!$force) {
            $existingUsers = $this->countRows($targetPdo, $targetPrefix . 'couch_users');
            $existingPages = $this->countRows($targetPdo, $targetPrefix . 'couch_pages');
            if ($existingUsers > 0 || $existingPages > 0) {
                throw new RuntimeException(sprintf(
                    'The target database already contains %d user(s) and %d page(s). Migrating replaces all of them and '
                    . 'regenerates content/. Use a fresh database or pass --force to overwrite.',
                    $existingUsers,
                    $existingPages,
                ));
            }
        }

        // 3. Stream instead of buffering whole tables (couch_data_text can be large).
        if ($driver === 'mysql') {
            foreach (['Pdo\Mysql::ATTR_USE_BUFFERED_QUERY', 'PDO::MYSQL_ATTR_USE_BUFFERED_QUERY'] as $constantName) {
                if (defined($constantName)) {
                    $attribute = constant($constantName);
                    if (is_int($attribute)) {
                        $source->setAttribute($attribute, false);
                    }
                    break;
                }
            }
        }

        // 4. Copy the tables atomically.
        $connection->transaction(function (PDO $dest) use ($source, $prefix, $targetPrefix, $present, &$warnings): void {
            foreach (self::legacyTables() as $baseTable) {
                $dest->exec('DELETE FROM ' . self::quote($targetPrefix . $baseTable));
            }
            foreach ($present as $baseTable) {
                $this->copyTable($source, $dest, $prefix . $baseTable, $targetPrefix . $baseTable, $warnings);
            }
        });

        // 5. Regenerate content/ and the index from what is now in SQLite.
        $projection = $this->rebuildProjection($targetPrefix);

        return [
            'templates' => $projection['templates'],
            'pages' => $projection['pages'],
            'users' => $this->countRows($targetPdo, $targetPrefix . 'couch_users'),
            'comments' => $this->countRows($targetPdo, $targetPrefix . 'couch_comments'),
            'relations' => $this->countRows($targetPdo, $targetPrefix . 'couch_relations'),
            'warnings' => array_values(array_merge($warnings, $projection['warnings'])),
        ];
    }

    /**
     * Regenerates content/ and the SQLite index from the legacy couch_* tables (the source of truth).
     * Everything generated before is removed first, so the call is idempotent and also cleans up stale
     * directories. A page that cannot be written is reported in "warnings" and does not stop the others.
     *
     * @return array{templates: int, pages: int, warnings: list<string>}
     */
    #[NoDiscard]
    public function rebuildProjection(string $prefix = ''): array
    {
        self::assertPrefix($prefix);
        $this->sqliteBridge->installLegacySchema($prefix);
        $connection = $this->sqliteBridge->connection();
        $pdo = $connection->pdo();
        $warnings = [];

        $this->syncService->purgeProjection();

        $tplStmt = $pdo->query('SELECT * FROM ' . self::quote($prefix . 'couch_templates') . ' WHERE COALESCE(deleted, 0) = 0 ORDER BY id');
        $tplRows = $tplStmt !== false ? $tplStmt->fetchAll(PDO::FETCH_ASSOC) : [];

        $fieldStmt = $pdo->prepare('SELECT * FROM ' . self::quote($prefix . 'couch_fields') . ' WHERE template_id = :tid AND COALESCE(deleted, 0) = 0 ORDER BY k_order ASC, id ASC');
        $folderStmt = $pdo->prepare('SELECT id, name, access_level FROM ' . self::quote($prefix . 'couch_folders') . ' WHERE template_id = :tid');
        $pageStmt = $pdo->prepare(
            'SELECT * FROM ' . self::quote($prefix . 'couch_pages')
            . ' WHERE template_id = :tid AND COALESCE(parent_id, 0) = 0 AND id > :after ORDER BY id ASC LIMIT ' . self::PAGE_BATCH,
        );
        $textStmt = $pdo->prepare('SELECT field_id, value FROM ' . self::quote($prefix . 'couch_data_text') . ' WHERE page_id = :pid');
        $numStmt = $pdo->prepare('SELECT field_id, value FROM ' . self::quote($prefix . 'couch_data_numeric') . ' WHERE page_id = :pid');

        $tplCount = 0;
        $pageCount = 0;

        foreach ($tplRows as $tplRow) {
            if (!is_array($tplRow)) {
                continue;
            }
            $tplId = self::intValue($tplRow['id'] ?? null);
            $tplName = is_string($tplRow['name'] ?? null) ? $tplRow['name'] : '';
            if ($tplId <= 0 || $tplName === '') {
                continue;
            }

            $fieldStmt->execute([':tid' => $tplId]);
            $fieldDefs = [];
            $fieldMapById = [];
            foreach ($fieldStmt->fetchAll(PDO::FETCH_ASSOC) as $fr) {
                if (!is_array($fr)) {
                    continue;
                }
                $fid = self::intValue($fr['id'] ?? null);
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
                    order: self::intValue($fr['k_order'] ?? null),
                    required: (bool) ($fr['required'] ?? 0),
                );
            }

            /** @var array<int, array{name: string, level: int}> $folders */
            $folders = [];
            $folderStmt->execute([':tid' => $tplId]);
            foreach ($folderStmt->fetchAll(PDO::FETCH_ASSOC) as $folderRow) {
                if (is_array($folderRow) && is_string($folderRow['name'] ?? null)) {
                    $folders[self::intValue($folderRow['id'] ?? null)] = [
                        'name' => $folderRow['name'],
                        'level' => self::intValue($folderRow['access_level'] ?? null),
                    ];
                }
            }

            $tplLevel = self::intValue($tplRow['access_level'] ?? null);
            $clonable = (bool) ($tplRow['clonable'] ?? 0);
            $schema = new TemplateSchema(
                name: $tplName,
                title: is_string($tplRow['title'] ?? null) ? $tplRow['title'] : '',
                description: is_string($tplRow['description'] ?? null) ? $tplRow['description'] : '',
                clonable: $clonable,
                commentable: (bool) ($tplRow['commentable'] ?? 0),
                dynamicFolders: (bool) ($tplRow['dynamic_folders'] ?? 0),
                nestedPages: (bool) ($tplRow['nested_pages'] ?? 0),
                gallery: (bool) ($tplRow['gallery'] ?? 0),
                hasGlobals: (bool) ($tplRow['has_globals'] ?? 0),
                hidden: (bool) ($tplRow['hidden'] ?? 0),
                accessLevel: $tplLevel,
                order: self::intValue($tplRow['k_order'] ?? null),
                fields: $fieldDefs,
                executable: (bool) ($tplRow['executable'] ?? 1),
                type: is_string($tplRow['type'] ?? null) ? $tplRow['type'] : '',
            );

            try {
                $this->syncService->saveSchema($schema);
            } catch (Throwable $e) {
                $warnings[] = sprintf('Template "%s" could not be written: %s', $tplName, $e->getMessage());
                continue;
            }
            ++$tplCount;

            $after = 0;
            do {
                $pageStmt->execute([':tid' => $tplId, ':after' => $after]);
                $pageRows = $pageStmt->fetchAll(PDO::FETCH_ASSOC);

                // one transaction per batch: fast, without holding the write lock for the whole rebuild
                $pageCount += $connection->transaction(function () use ($pageRows, $schema, $tplName, $tplLevel, $folders, $fieldMapById, $textStmt, $numStmt, &$warnings, &$after): int {
                    $saved = 0;
                    foreach ($pageRows as $pRow) {
                        if (!is_array($pRow)) {
                            continue;
                        }
                        $pid = self::intValue($pRow['id'] ?? null);
                        $after = max($after, $pid);
                        if ($pid <= 0) {
                            continue;
                        }

                        $fields = $this->readFieldValues($textStmt, $pid, $fieldMapById, '')
                            + $this->readFieldValues($numStmt, $pid, $fieldMapById, 0);

                        try {
                            $this->syncService->savePage(
                                $this->buildPageRecord($pRow, $pid, $tplName, $tplLevel, $folders, $fields),
                                $schema,
                            );
                            ++$saved;
                        } catch (Throwable $e) {
                            $warnings[] = sprintf('Page %d of template "%s" could not be written: %s', $pid, $tplName, $e->getMessage());
                        }
                    }

                    return $saved;
                });
            } while (count($pageRows) === self::PAGE_BATCH);
        }

        return [
            'templates' => $tplCount,
            'pages' => $pageCount,
            'warnings' => $warnings,
        ];
    }

    /**
     * @param array<array-key, mixed> $pRow
     * @param array<int, array{name: string, level: int}> $folders
     * @param array<string, mixed> $fields
     */
    private function buildPageRecord(array $pRow, int $pid, string $tplName, int $tplLevel, array $folders, array $fields): PageRecord
    {
        $slug = is_string($pRow['page_name'] ?? null) && trim($pRow['page_name']) !== ''
            ? trim($pRow['page_name'])
            : ('page-' . $pid);

        $folderId = self::intValue($pRow['page_folder_id'] ?? null, -1);
        $folder = $folderId > 0 ? ($folders[$folderId] ?? null) : null;
        $isMaster = (bool) ($pRow['is_master'] ?? 0);
        $publishDate = is_string($pRow['publish_date'] ?? null) && $pRow['publish_date'] !== '' ? $pRow['publish_date'] : null;

        return new PageRecord(
            id: $pid,
            templateName: $tplName,
            slug: $slug,
            title: is_string($pRow['page_title'] ?? null) ? $pRow['page_title'] : $slug,
            status: PageStatus::fromLegacyPage(self::intValue($pRow['status'] ?? null), $publishDate),
            // effective level: what the template and the folder demand is inherited by the page
            accessLevel: AccessLevel::effectiveRequirement(
                self::intValue($pRow['access_level'] ?? null),
                $tplLevel,
                $folder['level'] ?? 0,
            ),
            folderPath: $folder['name'] ?? null,
            publishDate: $publishDate,
            modificationDate: is_string($pRow['modification_date'] ?? null) && $pRow['modification_date'] !== '' ? $pRow['modification_date'] : null,
            isMaster: $isMaster,
            commentsCount: self::intValue($pRow['comments_count'] ?? null),
            commentsOpen: (bool) ($pRow['comments_open'] ?? 1),
            parentId: 0,
            fields: $fields,
        );
    }

    /**
     * @param array<int, string> $fieldMapById
     * @return array<string, mixed>
     */
    private function readFieldValues(PDOStatement $stmt, int $pageId, array $fieldMapById, string|int $default): array
    {
        $values = [];
        $stmt->execute([':pid' => $pageId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (!is_array($row) || !is_numeric($row['field_id'] ?? null)) {
                continue;
            }
            $fname = $fieldMapById[(int) $row['field_id']] ?? null;
            if ($fname !== null) {
                $values[$fname] = $row['value'] ?? $default;
            }
        }

        return $values;
    }

    /**
     * Streams one table from the source into the target. Only columns that exist on both sides are copied;
     * source columns the target does not have are reported once per table.
     *
     * @param list<string> $warnings
     * @param-out list<string> $warnings
     */
    private function copyTable(PDO $source, PDO $dest, string $sourceTable, string $targetTable, array &$warnings): void
    {
        $targetColumns = [];
        $info = $dest->query('PRAGMA table_info(' . self::quote($targetTable) . ')');
        foreach ($info !== false ? $info->fetchAll(PDO::FETCH_ASSOC) : [] as $column) {
            if (is_array($column) && is_string($column['name'] ?? null)) {
                $targetColumns[strtolower($column['name'])] = $column['name'];
            }
        }
        if ($targetColumns === []) {
            $warnings[] = sprintf('Target table "%s" does not exist; "%s" was not copied.', $targetTable, $sourceTable);

            return;
        }

        $rows = $source->query('SELECT * FROM `' . str_replace('`', '``', $sourceTable) . '`');
        if ($rows === false) {
            throw new RuntimeException(sprintf('Unable to read source table "%s".', $sourceTable));
        }

        $insert = null;
        $copyColumns = [];

        try {
            while (($row = $rows->fetch(PDO::FETCH_ASSOC)) !== false) {
                if (!is_array($row) || $row === []) {
                    continue;
                }

                if ($insert === null) {
                    $dropped = [];
                    foreach (array_keys($row) as $sourceColumn) {
                        $sourceColumn = (string) $sourceColumn;
                        if (isset($targetColumns[strtolower($sourceColumn)])) {
                            $copyColumns[$sourceColumn] = $targetColumns[strtolower($sourceColumn)];
                        } else {
                            $dropped[] = $sourceColumn;
                        }
                    }
                    if ($dropped !== []) {
                        $warnings[] = sprintf(
                            'Table "%s": source column(s) %s do not exist in the target and were dropped.',
                            $sourceTable,
                            implode(', ', $dropped),
                        );
                    }
                    if ($copyColumns === []) {
                        $warnings[] = sprintf('Table "%s": no column in common with the target; not copied.', $sourceTable);

                        return;
                    }

                    $insert = $dest->prepare(
                        'INSERT INTO ' . self::quote($targetTable)
                        . ' (' . implode(', ', array_map(self::quote(...), array_values($copyColumns))) . ')'
                        . ' VALUES (' . implode(', ', array_fill(0, count($copyColumns), '?')) . ')',
                    );
                }

                $values = [];
                foreach (array_keys($copyColumns) as $sourceColumn) {
                    $values[] = $row[$sourceColumn] ?? null;
                }

                try {
                    $insert->execute($values);
                } catch (PDOException $e) {
                    throw new RuntimeException(
                        sprintf('Unable to copy a row of "%s" into "%s": %s', $sourceTable, $targetTable, $e->getMessage()),
                        0,
                        $e,
                    );
                }
            }
        } finally {
            // an unbuffered MySQL result has to be released before the next query on that connection
            $rows->closeCursor();
        }
    }

    private function sourceTableExists(PDO $source, string $driver, string $table): bool
    {
        try {
            $stmt = match ($driver) {
                'mysql' => $source->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?'),
                'sqlite' => $source->prepare("SELECT COUNT(*) FROM sqlite_master WHERE type IN ('table', 'view') AND LOWER(name) = LOWER(?)"),
                default => null,
            };

            if ($stmt instanceof PDOStatement) {
                if (!$stmt->execute([$table])) {
                    return false;
                }
                $count = $stmt->fetchColumn();
                $stmt->closeCursor();

                return is_numeric($count) && (int) $count > 0;
            }

            // unknown driver (or silent error mode): probe the table itself
            $probe = $source->query('SELECT 1 FROM `' . str_replace('`', '``', $table) . '` WHERE 1 = 0');
            if ($probe === false) {
                return false;
            }
            $probe->closeCursor();

            return true;
        } catch (PDOException) {
            return false;
        }
    }

    private function assertSourceVersion(PDO $source, string $prefix): void
    {
        $version = null;
        try {
            $stmt = $source->prepare(
                'SELECT k_value FROM `' . str_replace('`', '``', $prefix . 'couch_settings') . "` WHERE k_key = 'k_couch_version'",
            );
            if ($stmt instanceof PDOStatement && $stmt->execute()) {
                $value = $stmt->fetchColumn();
                $stmt->closeCursor();
                $version = is_scalar($value) && $value !== false ? trim((string) $value) : null;
            }
        } catch (PDOException $e) {
            throw new RuntimeException('Unable to read the CouchCMS version of the source database: ' . $e->getMessage(), 0, $e);
        }

        if ($version === null || $version === '') {
            throw new RuntimeException(sprintf(
                'The source database has no "k_couch_version" setting, so its schema version is unknown. '
                . 'Upgrade the MySQL site with upstream CouchCMS %s first (log in to its admin panel once), then migrate.',
                self::LAST_UPSTREAM_VERSION,
            ));
        }

        if (version_compare($version, self::MIN_SOURCE_VERSION, '<')) {
            throw new RuntimeException(sprintf(
                'The source database is at CouchCMS version %s. Only databases at version %s or later can be migrated, '
                . 'because the per-version data upgrades of older releases are not included here. Upgrade the MySQL site '
                . 'with upstream CouchCMS %s first (install it over the old site and log in to the admin panel once), then migrate.',
                $version,
                self::MIN_SOURCE_VERSION,
                self::LAST_UPSTREAM_VERSION,
            ));
        }
    }

    /**
     * Since 2.4 a template cannot have two fields of the same name (unique index); a database of an older
     * release may still contain such a pair, which upstream's own upgrade would have stumbled over as well.
     */
    private function assertUniqueFieldNames(PDO $source, string $prefix): void
    {
        try {
            $stmt = $source->query(
                // backticks: understood by MySQL and by SQLite alike
                'SELECT template_id, name, COUNT(*) AS n FROM `' . str_replace('`', '``', $prefix . 'couch_fields')
                . '` GROUP BY template_id, name HAVING COUNT(*) > 1 ORDER BY template_id, name',
            );
            $rows = $stmt instanceof PDOStatement ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
        } catch (PDOException $e) {
            throw new RuntimeException('Unable to check the fields of the source database: ' . $e->getMessage(), 0, $e);
        }

        if ($rows === []) {
            return;
        }

        $names = [];
        foreach ($rows as $row) {
            $names[] = sprintf(
                '"%s" (template id %s, %s times)',
                is_scalar($row['name'] ?? null) ? (string) $row['name'] : '?',
                is_scalar($row['template_id'] ?? null) ? (string) $row['template_id'] : '?',
                is_scalar($row['n'] ?? null) ? (string) $row['n'] : '?',
            );
        }

        throw new RuntimeException(
            'The source database contains fields of the same name within one template, which is not allowed: '
            . implode(', ', $names) . '. Remove the superfluous rows from the table "' . $prefix . 'couch_fields" '
            . '(usually the ones marked as deleted), then migrate.',
        );
    }

    private function countRows(PDO $pdo, string $table): int
    {
        try {
            $stmt = $pdo->query('SELECT COUNT(*) FROM ' . self::quote($table));
        } catch (PDOException) {
            return 0;
        }

        return $stmt !== false ? (int) $stmt->fetchColumn() : 0;
    }

    private static function assertPrefix(string $prefix): void
    {
        if (preg_match('/^[A-Za-z0-9_]*$/', $prefix) !== 1) {
            throw new InvalidArgumentException('Invalid table prefix: only letters, digits and "_" are allowed.');
        }
    }

    private static function quote(string $identifier): string
    {
        return '"' . str_replace('"', '""', $identifier) . '"';
    }

    private static function intValue(mixed $value, int $default = 0): int
    {
        return is_numeric($value) ? (int) $value : $default;
    }
}
