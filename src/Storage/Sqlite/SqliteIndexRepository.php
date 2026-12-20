<?php

declare(strict_types=1);

namespace CouchCMS\Storage\Sqlite;

use CouchCMS\Domain\PageRecord;
use CouchCMS\Domain\PageStatus;
use CouchCMS\Domain\TemplateSchema;
use InvalidArgumentException;
use NoDiscard;
use PDO;

final readonly class SqliteIndexRepository
{
    /**
     * Pages store their effective level (template and folder levels folded in), but the template level can
     * change without any page being saved again. The level in templates_meta is therefore enforced as well.
     * (The CAST matters: parameters are bound as text, and without column affinity on the left-hand side
     * SQLite would order every integer before every text value.)
     */
    private const string TEMPLATE_LEVEL_GUARD
        = 'COALESCE((SELECT m.access_level FROM templates_meta m WHERE m.name = p.template_name), 0) <= CAST(:viewer_level_tpl AS INTEGER)';

    public function __construct(
        private SqliteConnection $connection,
    ) {}

    public function nextPageId(): int
    {
        $pdo = $this->connection->pdo();
        $stmt = $pdo->query('SELECT COALESCE(MAX(id), 0) + 1 FROM pages_index');
        $val = $stmt !== false ? $stmt->fetchColumn() : false;

        return is_numeric($val) ? (int) $val : 1;
    }

    public function upsertSchemaMeta(TemplateSchema $schema, string $schemaHash): void
    {
        $this->connection->transaction(static function (PDO $pdo) use ($schema, $schemaHash): void {
            $stmt = $pdo->prepare(<<<'SQL'
                INSERT INTO templates_meta (
                    name, title, description, clonable, commentable, dynamic_folders,
                    nested_pages, gallery, has_globals, hidden, access_level, sort_order, schema_hash
                ) VALUES (
                    :name, :title, :description, :clonable, :commentable, :dynamic_folders,
                    :nested_pages, :gallery, :has_globals, :hidden, :access_level, :sort_order, :schema_hash
                )
                ON CONFLICT(name) DO UPDATE SET
                    title = excluded.title,
                    description = excluded.description,
                    clonable = excluded.clonable,
                    commentable = excluded.commentable,
                    dynamic_folders = excluded.dynamic_folders,
                    nested_pages = excluded.nested_pages,
                    gallery = excluded.gallery,
                    has_globals = excluded.has_globals,
                    hidden = excluded.hidden,
                    access_level = excluded.access_level,
                    sort_order = excluded.sort_order,
                    schema_hash = excluded.schema_hash
            SQL);

            $stmt->execute([
                ':name' => $schema->name,
                ':title' => $schema->title,
                ':description' => $schema->description,
                ':clonable' => $schema->clonable ? 1 : 0,
                ':commentable' => $schema->commentable ? 1 : 0,
                ':dynamic_folders' => $schema->dynamicFolders ? 1 : 0,
                ':nested_pages' => $schema->nestedPages ? 1 : 0,
                ':gallery' => $schema->gallery ? 1 : 0,
                ':has_globals' => $schema->hasGlobals ? 1 : 0,
                ':hidden' => $schema->hidden ? 1 : 0,
                ':access_level' => $schema->requiredLevel,
                ':sort_order' => $schema->order,
                ':schema_hash' => $schemaHash,
            ]);
        });
    }

    public function upsertPage(
        PageRecord $page,
        ?TemplateSchema $schema,
        int $fileMtime,
        string $fileHash,
    ): void {
        $this->connection->transaction(static function (PDO $pdo) use ($page, $schema, $fileMtime, $fileHash): void {
            // A different id may still hold this (template, slug) pair: a row left behind by a rename or by a
            // page that was removed without the index noticing. Page names are unique per template in the
            // legacy tables, so that row is stale and must go, or UNIQUE(template_name, slug) rejects the upsert.
            $stale = $pdo->prepare('SELECT id FROM pages_index WHERE template_name = :tpl AND slug = :slug AND id <> :id');
            $stale->execute([':tpl' => $page->templateName, ':slug' => $page->slug, ':id' => $page->id]);
            $staleIds = [];
            while (($staleId = $stale->fetchColumn()) !== false) {
                if (is_numeric($staleId)) {
                    $staleIds[] = (int) $staleId;
                }
            }
            foreach ($staleIds as $staleId) {
                self::deleteRowsForPage($pdo, $staleId);
            }

            $stmt = $pdo->prepare(<<<'SQL'
                INSERT INTO pages_index (
                    id, template_name, slug, title, status, access_level, folder_path,
                    parent_id, is_master, publish_date, modification_date,
                    comments_count, comments_open, file_mtime, file_hash
                ) VALUES (
                    :id, :template_name, :slug, :title, :status, :access_level, :folder_path,
                    :parent_id, :is_master, :publish_date, :modification_date,
                    :comments_count, :comments_open, :file_mtime, :file_hash
                )
                ON CONFLICT(id) DO UPDATE SET
                    template_name = excluded.template_name,
                    slug = excluded.slug,
                    title = excluded.title,
                    status = excluded.status,
                    access_level = excluded.access_level,
                    folder_path = excluded.folder_path,
                    parent_id = excluded.parent_id,
                    is_master = excluded.is_master,
                    publish_date = excluded.publish_date,
                    modification_date = excluded.modification_date,
                    comments_count = excluded.comments_count,
                    comments_open = excluded.comments_open,
                    file_mtime = excluded.file_mtime,
                    file_hash = excluded.file_hash
            SQL);

            $stmt->execute([
                ':id' => $page->id,
                ':template_name' => $page->templateName,
                ':slug' => $page->slug,
                ':title' => $page->title,
                ':status' => $page->status->value,
                ':access_level' => $page->requiredLevel,
                ':folder_path' => $page->folderPath,
                ':parent_id' => $page->parentId,
                ':is_master' => $page->isMaster ? 1 : 0,
                ':publish_date' => $page->publishDate,
                ':modification_date' => $page->modificationDate,
                ':comments_count' => $page->commentsCount,
                ':comments_open' => $page->commentsOpen ? 1 : 0,
                ':file_mtime' => $fileMtime,
                ':file_hash' => $fileHash,
            ]);

            $pdo->prepare('DELETE FROM field_index_text WHERE page_id = :pid')->execute([':pid' => $page->id]);
            $pdo->prepare('DELETE FROM field_index_numeric WHERE page_id = :pid')->execute([':pid' => $page->id]);
            $pdo->prepare('DELETE FROM pages_fts WHERE page_id = :pid')->execute([':pid' => $page->id]);

            $textStmt = $pdo->prepare('INSERT INTO field_index_text (page_id, field_name, field_value) VALUES (:pid, :fname, :fval)');
            $numStmt = $pdo->prepare('INSERT INTO field_index_numeric (page_id, field_name, numeric_value) VALUES (:pid, :fname, :nval)');
            $ftsTextChunks = [];

            foreach ($page->fields as $fieldName => $rawValue) {
                $strValue = is_scalar($rawValue)
                    ? (string) $rawValue
                    : (string) json_encode($rawValue, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);

                $def = $schema?->getField($fieldName);
                $isNumeric = ($def instanceof \CouchCMS\Domain\FieldDefinition && in_array($def->searchType, ['integer', 'decimal'], true))
                    || ($def?->type->isNumericSearchable() ?? false);

                if ($isNumeric && is_numeric($strValue)) {
                    $numStmt->execute([
                        ':pid' => $page->id,
                        ':fname' => $fieldName,
                        ':nval' => (float) $strValue,
                    ]);
                } else {
                    $plainText = trim(strip_tags($strValue));
                    $textStmt->execute([
                        ':pid' => $page->id,
                        ':fname' => $fieldName,
                        ':fval' => mb_substr($strValue, 0, 4096),
                    ]);
                    if ($plainText !== '') {
                        $ftsTextChunks[] = $plainText;
                    }
                }
            }

            $ftsStmt = $pdo->prepare(<<<'SQL'
                INSERT INTO pages_fts (page_id, template_name, title, slug, content)
                VALUES (:pid, :tpl, :title, :slug, :content)
            SQL);
            $ftsStmt->execute([
                ':pid' => $page->id,
                ':tpl' => $page->templateName,
                ':title' => $page->title,
                ':slug' => $page->slug,
                ':content' => implode("\n", $ftsTextChunks),
            ]);
        });
    }

    /**
     * Removes the index row stored under (template, slug). When $onlyId is given the row is left alone
     * unless it belongs to that page id.
     */
    public function deletePageByKey(string $templateName, string $slug, ?int $onlyId = null): void
    {
        $this->connection->transaction(static function (PDO $pdo) use ($templateName, $slug, $onlyId): void {
            $find = $pdo->prepare('SELECT id FROM pages_index WHERE template_name = :tpl AND slug = :slug');
            $find->execute([':tpl' => $templateName, ':slug' => $slug]);

            $id = $find->fetchColumn();
            $find->closeCursor();
            if (is_numeric($id) && ($onlyId === null || (int) $id === $onlyId)) {
                self::deleteRowsForPage($pdo, (int) $id);
            }
        });
    }

    public function deletePageById(int $pageId): void
    {
        $this->connection->transaction(static function (PDO $pdo) use ($pageId): void {
            self::deleteRowsForPage($pdo, $pageId);
        });
    }

    /**
     * Where the index currently stores the given page id (null when it is not indexed).
     *
     * @return array{template: string, slug: string}|null
     */
    #[NoDiscard]
    public function findPageLocationById(int $pageId): ?array
    {
        $stmt = $this->connection->pdo()->prepare('SELECT template_name, slug FROM pages_index WHERE id = :id');
        $stmt->execute([':id' => $pageId]);
        $row = $stmt->fetch();
        $stmt->closeCursor();

        if (!is_array($row) || !is_string($row['template_name'] ?? null) || !is_string($row['slug'] ?? null)) {
            return null;
        }

        return ['template' => $row['template_name'], 'slug' => $row['slug']];
    }

    /**
     * Template names that have index rows or schema metadata.
     *
     * @return list<string>
     */
    #[NoDiscard]
    public function listIndexedTemplates(): array
    {
        $stmt = $this->connection->pdo()->query(
            'SELECT template_name AS name FROM pages_index UNION SELECT name FROM templates_meta ORDER BY 1',
        );

        $names = [];
        if ($stmt !== false) {
            while (($name = $stmt->fetchColumn()) !== false) {
                if (is_string($name)) {
                    $names[] = $name;
                }
            }
        }

        return $names;
    }

    /**
     * Drops every index row and the schema metadata of one template. Returns the number of pages removed.
     */
    public function deleteTemplate(string $templateName): int
    {
        return $this->connection->transaction(static function (PDO $pdo) use ($templateName): int {
            $count = $pdo->prepare('SELECT COUNT(*) FROM pages_index WHERE template_name = :tpl');
            $count->execute([':tpl' => $templateName]);
            $removed = (int) $count->fetchColumn();
            $count->closeCursor();

            $in = '(SELECT id FROM pages_index WHERE template_name = :tpl)';
            $pdo->prepare('DELETE FROM pages_fts WHERE page_id IN ' . $in)->execute([':tpl' => $templateName]);
            $pdo->prepare('DELETE FROM field_index_text WHERE page_id IN ' . $in)->execute([':tpl' => $templateName]);
            $pdo->prepare('DELETE FROM field_index_numeric WHERE page_id IN ' . $in)->execute([':tpl' => $templateName]);
            $pdo->prepare('DELETE FROM pages_index WHERE template_name = :tpl')->execute([':tpl' => $templateName]);
            $pdo->prepare('DELETE FROM templates_meta WHERE name = :tpl')->execute([':tpl' => $templateName]);

            return $removed;
        });
    }

    /**
     * Empties the page projection (index rows, field indexes, FTS and schema metadata).
     */
    public function purge(bool $includeSchemaMeta = true): void
    {
        $this->connection->transaction(static function (PDO $pdo) use ($includeSchemaMeta): void {
            $pdo->exec('DELETE FROM pages_fts');
            $pdo->exec('DELETE FROM field_index_text');
            $pdo->exec('DELETE FROM field_index_numeric');
            $pdo->exec('DELETE FROM pages_index');
            if ($includeSchemaMeta) {
                $pdo->exec('DELETE FROM templates_meta');
            }
        });
    }

    /**
     * @return array<string, array{id: int, mtime: int, hash: string}>
     */
    #[NoDiscard]
    public function findIndexedFingerprints(string $templateName): array
    {
        $pdo = $this->connection->pdo();
        $stmt = $pdo->prepare('SELECT id, slug, file_mtime, file_hash FROM pages_index WHERE template_name = :tpl');
        $stmt->execute([':tpl' => $templateName]);

        $map = [];
        while (($row = $stmt->fetch()) !== false) {
            if (!is_array($row) || !is_string($row['slug'] ?? null)) {
                continue;
            }
            $map[$row['slug']] = [
                'id' => is_numeric($row['id'] ?? null) ? (int) $row['id'] : 0,
                'mtime' => is_numeric($row['file_mtime'] ?? null) ? (int) $row['file_mtime'] : 0,
                'hash' => is_string($row['file_hash'] ?? null) ? $row['file_hash'] : '',
            ];
        }

        return $map;
    }

    /**
     * Queries indexed pages while unconditionally enforcing access_level <= $viewerAccessLevel.
     *
     * @param list<array{field: string, op: string, value: string|int|float, numeric?: bool}> $fieldFilters
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    #[NoDiscard]
    public function queryPages(
        string $templateName,
        int $viewerAccessLevel,
        ?string $folderPath = null,
        array $fieldFilters = [],
        string $orderBy = 'publish_date',
        string $orderDir = 'DESC',
        int $limit = 50,
        int $offset = 0,
        bool $includeDrafts = false,
    ): array {
        $pdo = $this->connection->pdo();
        $where = ['p.template_name = :tpl', 'p.access_level <= :viewer_level', self::TEMPLATE_LEVEL_GUARD];
        $params = [
            ':tpl' => $templateName,
            ':viewer_level' => $viewerAccessLevel,
            ':viewer_level_tpl' => $viewerAccessLevel,
        ];

        if (!$includeDrafts) {
            $where[] = 'p.status = :status';
            $params[':status'] = PageStatus::Published->value;
        }

        if ($folderPath !== null && $folderPath !== '') {
            $where[] = 'p.folder_path = :folder';
            $params[':folder'] = $folderPath;
        }

        $joins = [];
        foreach ($fieldFilters as $idx => $filter) {
            $alias = 'f' . $idx;
            $fnameKey = ':fn_' . $idx;
            $fvalKey = ':fv_' . $idx;
            $op = match ($filter['op']) {
                '=', '==' => '=',
                '!=', '<>' => '!=',
                '<' => '<',
                '<=' => '<=',
                '>' => '>',
                '>=' => '>=',
                'like' => 'LIKE',
                default => throw new InvalidArgumentException('Unsupported filter operator: ' . $filter['op']),
            };

            if ($filter['numeric'] ?? false) {
                $joins[] = "INNER JOIN field_index_numeric {$alias} ON {$alias}.page_id = p.id AND {$alias}.field_name = {$fnameKey}";
                $where[] = "{$alias}.numeric_value {$op} {$fvalKey}";
                $params[$fnameKey] = $filter['field'];
                $params[$fvalKey] = (float) $filter['value'];
            } else {
                $joins[] = "INNER JOIN field_index_text {$alias} ON {$alias}.page_id = p.id AND {$alias}.field_name = {$fnameKey}";
                $where[] = "{$alias}.field_value {$op} {$fvalKey}";
                $params[$fnameKey] = $filter['field'];
                $params[$fvalKey] = (string) $filter['value'];
            }
        }

        $joinSql = implode(' ', $joins);
        $whereSql = implode(' AND ', $where);

        $countStmt = $pdo->prepare("SELECT COUNT(*) FROM pages_index p {$joinSql} WHERE {$whereSql}");
        $countStmt->execute($params);

        $total = (int) $countStmt->fetchColumn();

        $direction = strtoupper($orderDir) === 'ASC' ? 'ASC' : 'DESC';
        $orderSql = match ($orderBy) {
            'title' => "p.title {$direction}",
            'slug' => "p.slug {$direction}",
            'id' => "p.id {$direction}",
            'modification_date' => "p.modification_date {$direction}",
            'comments_count' => "p.comments_count {$direction}",
            default => "p.publish_date {$direction}, p.id {$direction}",
        };

        $safeLimit = max(1, min(1000, $limit));
        $safeOffset = max(0, $offset);

        $dataStmt = $pdo->prepare("SELECT p.* FROM pages_index p {$joinSql} WHERE {$whereSql} ORDER BY {$orderSql} LIMIT {$safeLimit} OFFSET {$safeOffset}");
        $dataStmt->execute($params);

        /** @var list<array<string, mixed>> $rows */
        $rows = [];
        while (($row = $dataStmt->fetch()) !== false) {
            if (is_array($row)) {
                $rows[] = $row;
            }
        }

        return [
            'rows' => $rows,
            'total' => $total,
        ];
    }

    /**
     * Full-text search via SQLite FTS5 enforcing template scope and viewer access_level.
     *
     * @return list<array<string, mixed>>
     */
    #[NoDiscard]
    public function searchPages(
        string $rawQuery,
        ?string $templateName,
        int $viewerAccessLevel,
        int $limit = 20,
        int $offset = 0,
    ): array {
        $matchQuery = $this->sanitizeFtsQuery($rawQuery);
        if ($matchQuery === '') {
            return [];
        }

        $pdo = $this->connection->pdo();
        $where = ['pages_fts MATCH :q', 'p.status = :status', 'p.access_level <= :viewer_level', self::TEMPLATE_LEVEL_GUARD];
        $params = [
            ':q' => $matchQuery,
            ':status' => PageStatus::Published->value,
            ':viewer_level' => $viewerAccessLevel,
            ':viewer_level_tpl' => $viewerAccessLevel,
        ];

        if ($templateName !== null && $templateName !== '') {
            $where[] = 'p.template_name = :tpl';
            $params[':tpl'] = $templateName;
        }

        $safeLimit = max(1, min(500, $limit));
        $safeOffset = max(0, $offset);
        $whereSql = implode(' AND ', $where);

        $sql = <<<SQL
            SELECT p.*, bm25(pages_fts) AS rank_score, snippet(pages_fts, 4, '<mark>', '</mark>', '...', 24) AS snippet
            FROM pages_fts
            INNER JOIN pages_index p ON p.id = pages_fts.page_id
            WHERE {$whereSql}
            ORDER BY rank_score ASC
            LIMIT {$safeLimit} OFFSET {$safeOffset}
        SQL;

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        /** @var list<array<string, mixed>> $rows */
        $rows = [];
        while (($row = $stmt->fetch()) !== false) {
            if (is_array($row)) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * Safe parameterized aggregation backing <cms:aggregate> without raw SQL.
     *
     * @param string|null $publishedBefore site-local 'Y-m-d H:i:s' timestamp; pages scheduled for this
     *                                     moment or later are left out (null = include scheduled pages)
     */
    #[NoDiscard]
    public function aggregate(
        string $op,
        string $templateName,
        ?string $fieldName,
        int $viewerAccessLevel,
        ?string $publishedBefore = null,
    ): float|int {
        $normalizedOp = strtolower(trim($op));
        $sqlFunc = match ($normalizedOp) {
            'count' => 'COUNT',
            'sum' => 'SUM',
            'avg' => 'AVG',
            'min' => 'MIN',
            'max' => 'MAX',
            default => throw new InvalidArgumentException('Unsupported aggregate operation: ' . $op),
        };

        $pdo = $this->connection->pdo();
        $params = [
            ':tpl' => $templateName,
            ':status' => PageStatus::Published->value,
            ':viewer_level' => $viewerAccessLevel,
            ':viewer_level_tpl' => $viewerAccessLevel,
        ];
        $guard = self::TEMPLATE_LEVEL_GUARD;
        if ($publishedBefore !== null && $publishedBefore !== '') {
            // publish_date holds the legacy 'Y-m-d H:i:s' site time, which sorts chronologically as text
            $guard .= ' AND (p.publish_date IS NULL OR p.publish_date < :published_before)';
            $params[':published_before'] = $publishedBefore;
        }

        if ($sqlFunc === 'COUNT' && ($fieldName === null || $fieldName === '')) {
            $stmt = $pdo->prepare(<<<SQL
                SELECT COUNT(*)
                FROM pages_index p
                WHERE p.template_name = :tpl AND p.status = :status AND p.access_level <= :viewer_level AND {$guard}
            SQL);
            $stmt->execute($params);
            $val = $stmt->fetchColumn();

            return is_numeric($val) ? (int) $val : 0;
        }

        if ($fieldName === null || $fieldName === '') {
            throw new InvalidArgumentException('Field name is required for numeric aggregate operation.');
        }

        $params[':fname'] = $fieldName;
        $stmt = $pdo->prepare(<<<SQL
            SELECT {$sqlFunc}(n.numeric_value)
            FROM field_index_numeric n
            INNER JOIN pages_index p ON p.id = n.page_id
            WHERE p.template_name = :tpl AND p.status = :status AND p.access_level <= :viewer_level AND {$guard}
                AND n.field_name = :fname
        SQL);
        $stmt->execute($params);

        $val = $stmt->fetchColumn();

        if (!is_numeric($val)) {
            return $sqlFunc === 'COUNT' ? 0 : 0.0;
        }

        return $sqlFunc === 'COUNT' ? (int) $val : (float) $val;
    }

    private static function deleteRowsForPage(PDO $pdo, int $pageId): void
    {
        $pdo->prepare('DELETE FROM pages_fts WHERE page_id = :pid')->execute([':pid' => $pageId]);
        $pdo->prepare('DELETE FROM field_index_text WHERE page_id = :pid')->execute([':pid' => $pageId]);
        $pdo->prepare('DELETE FROM field_index_numeric WHERE page_id = :pid')->execute([':pid' => $pageId]);
        $pdo->prepare('DELETE FROM pages_index WHERE id = :pid')->execute([':pid' => $pageId]);
    }

    private function sanitizeFtsQuery(string $rawQuery): string
    {
        $terms = preg_split('/\s+/', trim($rawQuery)) ?: [];
        $safe = [];
        foreach ($terms as $term) {
            $cleaned = preg_replace('/[^\p{L}\p{N}_-]+/u', '', $term);
            if (is_string($cleaned) && $cleaned !== '') {
                $safe[] = '"' . $cleaned . '"*';
            }
        }

        return implode(' ', $safe);
    }
}
