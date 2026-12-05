<?php

declare(strict_types=1);

namespace CouchCMS\Storage\Sqlite;

use PDO;

/**
 * Drop-in SQLite WAL compatibility bridge replacing CouchCMS legacy MySQL KDB and mysql2i.
 */
final class LegacyDatabaseBridge
{
    public mixed $conn = 1;

    public mixed $result = null;

    public int $rows_affected = 0;

    public int $last_insert_id = 0;

    public int $ref = 0;

    public int $debug = 0;

    public int $selects = 0;

    public int $inserts = 0;

    public int $updates = 0;

    public int $deletes = 0;

    public int $queries = 0;

    public float $query_time = 0.0;

    private int $lastFoundRows = 0;

    private readonly SqliteConnection $connection;

    private readonly string $lockDir;

    /** @var array<string, resource> */
    private array $locks = [];

    public function __construct(
        ?string $sqlitePath = null,
        ?SqliteConnection $connection = null,
    ) {
        $resolvedPath = $sqlitePath;
        if ($connection instanceof SqliteConnection) {
            $this->connection = $connection;
            $resolvedPath ??= $connection->databasePath();
        } else {
            $defaultPath = dirname(__DIR__, 3) . '/storage/database/couch.sqlite';
            $resolvedPath ??= $defaultPath;
            $this->connection = new SqliteConnection($resolvedPath);
        }

        $this->lockDir = $resolvedPath === ':memory:'
            ? sys_get_temp_dir() . '/couchcms_locks_' . bin2hex(random_bytes(4))
            : dirname($resolvedPath) . '/../locks';
    }

    public function __destruct()
    {
        foreach (array_keys($this->locks) as $name) {
            $this->release_lock($name);
        }
    }

    public function connection(): SqliteConnection
    {
        return $this->connection;
    }

    public function connect(): int
    {
        $pdo = $this->connection->pdo();
        $this->registerMysqlCompatibilityFunctions($pdo);
        $this->conn = $pdo;

        return 1;
    }

    public function disconnect(): void
    {
        $this->conn = 0;
    }

    public function _query(string $sql): mixed
    {
        $sql = trim($sql);
        if ($sql === '') {
            return null;
        }

        $pdo = $this->ensurePdo();
        $t = $this->debug ? microtime(true) : 0.0;

        $hadFoundRowsCalc = false;
        $rewritten = $this->translateSql($sql, $hadFoundRowsCalc);
        $stmt = $pdo->prepare($rewritten);
        $stmt->execute();

        if ($this->debug) {
            $this->query_time += (microtime(true) - $t);
        }

        if ($hadFoundRowsCalc) {
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $this->lastFoundRows = count($rows);
            $this->result = $rows;
        } else {
            $this->rows_affected = $stmt->rowCount();
            $lastId = $pdo->lastInsertId();
            if ($lastId !== false && is_numeric($lastId) && (int) $lastId > 0) {
                $this->last_insert_id = (int) $lastId;
            }
            $this->result = $stmt;
        }

        ++$this->queries;

        return $this->result;
    }

    /**
     * @param list<string> $params
     * @return list<array<string, mixed>>
     */
    public function select(string $tbl, array $params, string $clause = '', mixed $distinct = ''): array
    {
        $fields = implode(', ', $params);
        $sql = $distinct ? 'SELECT DISTINCT ' : 'SELECT ';
        $sql .= $fields . ' FROM ' . $tbl;
        if ($clause !== '') {
            $sql .= ' WHERE ' . $clause;
        }

        $rows = $this->raw_select($sql);
        ++$this->selects;

        return $rows;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function raw_select(string $sql): array
    {
        $trimmed = trim($sql);
        if ($trimmed === '') {
            return [];
        }

        if (preg_match('/^\s*SELECT\s+FOUND_ROWS\s*\(\s*\)/i', $trimmed) === 1) {
            ++$this->queries;

            return [['cnt' => $this->lastFoundRows, 'FOUND_ROWS()' => $this->lastFoundRows]];
        }

        $pdo = $this->ensurePdo();
        $hadFoundRowsCalc = false;
        $rewritten = $this->translateSql($trimmed, $hadFoundRowsCalc);
        $stmt = $pdo->query($rewritten);
        ++$this->queries;

        if ($stmt === false) {
            return [];
        }

        $rows = [];
        while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
            if (is_array($row)) {
                $rows[] = $row;
            }
        }

        if ($hadFoundRowsCalc) {
            $this->lastFoundRows = count($rows);
        }

        return $rows;
    }

    /**
     * Executes raw SQL and returns rows indexed numerically (replacing legacy mysql_fetch_row loops).
     *
     * @return list<list<mixed>>
     */
    public function raw_select_rows(string $sql): array
    {
        $pdo = $this->ensurePdo();
        $hadFoundRowsCalc = false;
        $rewritten = $this->translateSql(trim($sql), $hadFoundRowsCalc);
        $stmt = $pdo->query($rewritten);
        ++$this->queries;

        if ($stmt === false) {
            return [];
        }

        $rows = [];
        while (($row = $stmt->fetch(PDO::FETCH_NUM)) !== false) {
            if (is_array($row)) {
                $rows[] = array_values($row);
            }
        }

        if ($hadFoundRowsCalc) {
            $this->lastFoundRows = count($rows);
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $params
     */
    public function insert(string $tbl, array $params): int
    {
        if ($params === []) {
            return 0;
        }

        $pdo = $this->ensurePdo();
        $cols = array_keys($params);
        $placeholders = array_map(static fn(string $c): string => ':col_' . preg_replace('/[^A-Za-z0-9_]/', '_', $c), $cols);

        $sql = 'INSERT INTO ' . $tbl . ' (' . implode(', ', $cols) . ') VALUES (' . implode(', ', $placeholders) . ')';
        $stmt = $pdo->prepare($sql);
        foreach ($cols as $idx => $col) {
            $val = $params[$col];
            $stmt->bindValue($placeholders[$idx], is_bool($val) ? (int) $val : $val);
        }

        $stmt->execute();
        ++$this->queries;
        ++$this->inserts;
        $this->rows_affected = $stmt->rowCount();
        $lastId = $pdo->lastInsertId();
        $this->last_insert_id = ($lastId !== false && is_numeric($lastId)) ? (int) $lastId : 0;

        return $this->rows_affected;
    }

    /**
     * @param array<string, mixed> $params
     */
    public function update(string $tbl, array $params, string $clause = ''): int
    {
        if ($params === []) {
            return 0;
        }

        $pdo = $this->ensurePdo();
        $sets = [];
        $bindings = [];
        $idx = 0;

        foreach ($params as $col => $val) {
            $ph = ':u_' . $idx;
            ++$idx;
            $sets[] = $col . ' = ' . $ph;
            $bindings[$ph] = is_bool($val) ? (int) $val : $val;
        }

        $sql = 'UPDATE ' . $tbl . ' SET ' . implode(', ', $sets);
        if ($clause !== '') {
            $ignored = false;
            $sql .= ' WHERE ' . $this->translateSql($clause, $ignored);
        }

        $stmt = $pdo->prepare($sql);
        foreach ($bindings as $ph => $val) {
            $stmt->bindValue($ph, $val);
        }

        $stmt->execute();
        ++$this->queries;
        ++$this->updates;
        $this->rows_affected = $stmt->rowCount();

        return $this->rows_affected;
    }

    public function delete(string $tbl, string $clause = ''): int
    {
        $pdo = $this->ensurePdo();
        $sql = 'DELETE FROM ' . $tbl;
        if ($clause !== '') {
            $ignored = false;
            $sql .= ' WHERE ' . $this->translateSql($clause, $ignored);
        }

        $stmt = $pdo->prepare($sql);
        $stmt->execute();
        ++$this->queries;
        ++$this->deletes;
        $this->rows_affected = $stmt->rowCount();

        return $this->rows_affected;
    }

    public function sanitize(mixed $str): string
    {
        if (is_bool($str)) {
            return $str ? '1' : '0';
        }
        if (!is_scalar($str)) {
            return '';
        }

        // Standard SQL / SQLite string literal escaping (inside surrounding '...' quotes)
        return str_replace(["\0", "'"], ['', "''"], (string) $str);
    }

    public function begin(): void
    {
        if ($this->ref === 0) {
            $pdo = $this->ensurePdo();
            if (!$pdo->inTransaction()) {
                $pdo->exec('BEGIN IMMEDIATE');
            }
        }
        ++$this->ref;
    }

    public function commit(): void
    {
        if ($this->ref > 0) {
            --$this->ref;
        }
        if ($this->ref === 0) {
            $pdo = $this->ensurePdo();
            if ($pdo->inTransaction()) {
                $pdo->exec('COMMIT');
            }
        }
    }

    public function rollback(): void
    {
        $this->ref = 0;
        $pdo = $this->ensurePdo();
        if ($pdo->inTransaction()) {
            $pdo->exec('ROLLBACK');
        }
    }

    public function get_lock(string $name): int
    {
        if (isset($this->locks[$name])) {
            return 1;
        }

        $handle = $this->openLockHandle($name);
        if ($handle === null) {
            return 0;
        }

        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            return 0;
        }

        $this->locks[$name] = $handle;

        return 1;
    }

    public function release_lock(string $name): int
    {
        if (!isset($this->locks[$name])) {
            return 0;
        }

        $handle = $this->locks[$name];
        unset($this->locks[$name]);
        @flock($handle, LOCK_UN);
        @fclose($handle);

        return 1;
    }

    public function is_free_lock(string $name): int
    {
        if (isset($this->locks[$name])) {
            return 0;
        }

        $handle = $this->openLockHandle($name);
        if ($handle === null) {
            return 0;
        }

        $acquired = flock($handle, LOCK_EX | LOCK_NB);
        if ($acquired) {
            flock($handle, LOCK_UN);
        }
        fclose($handle);

        return $acquired ? 1 : 0;
    }

    /**
     * @return resource|null
     */
    private function openLockHandle(string $name)
    {
        if (!is_dir($this->lockDir) && !@mkdir($this->lockDir, 0o750, true) && !is_dir($this->lockDir)) {
            return null;
        }

        $path = $this->lockDir . '/' . hash('sha256', $name) . '.lock';
        $handle = @fopen($path, 'c+');

        return is_resource($handle) ? $handle : null;
    }

    public function is_table_exists(string $tbl): bool
    {
        $pdo = $this->ensurePdo();
        $stmt = $pdo->prepare("SELECT 1 FROM sqlite_master WHERE type='table' AND name = :name");
        $stmt->execute([':name' => $tbl]);

        return $stmt->fetchColumn() !== false;
    }

    public function installLegacySchema(string $prefix = ''): void
    {
        new SqliteSchema($this->connection)->migrate();

        $this->connection->transaction(static function (PDO $pdo) use ($prefix): void {
            $ddls = [
                "CREATE TABLE IF NOT EXISTS `{$prefix}couch_comments` (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    tpl_id INTEGER NOT NULL DEFAULT 0,
                    page_id INTEGER NOT NULL DEFAULT 0,
                    user_id INTEGER DEFAULT 0,
                    name TEXT DEFAULT '',
                    email TEXT DEFAULT '',
                    link TEXT DEFAULT '',
                    ip_addr TEXT DEFAULT '',
                    date TEXT DEFAULT '',
                    data TEXT DEFAULT '',
                    approved INTEGER DEFAULT 0
                )",
                "CREATE TABLE IF NOT EXISTS `{$prefix}couch_data_numeric` (
                    page_id INTEGER NOT NULL,
                    field_id INTEGER NOT NULL,
                    value REAL DEFAULT 0.0,
                    PRIMARY KEY (page_id, field_id)
                )",
                "CREATE TABLE IF NOT EXISTS `{$prefix}couch_data_text` (
                    page_id INTEGER NOT NULL,
                    field_id INTEGER NOT NULL,
                    value TEXT DEFAULT '',
                    search_value TEXT DEFAULT '',
                    PRIMARY KEY (page_id, field_id)
                )",
                "CREATE TABLE IF NOT EXISTS `{$prefix}couch_fields` (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    template_id INTEGER NOT NULL,
                    name TEXT NOT NULL,
                    label TEXT DEFAULT '',
                    k_desc TEXT DEFAULT '',
                    k_type TEXT NOT NULL,
                    hidden INTEGER DEFAULT 0,
                    search_type TEXT DEFAULT 'text',
                    k_order INTEGER DEFAULT 0,
                    data TEXT DEFAULT '',
                    default_data TEXT DEFAULT '',
                    required INTEGER DEFAULT 0,
                    deleted INTEGER DEFAULT 0,
                    validator TEXT DEFAULT '',
                    validator_msg TEXT DEFAULT '',
                    k_separator TEXT DEFAULT '',
                    val_separator TEXT DEFAULT '',
                    opt_values TEXT DEFAULT '',
                    opt_selected TEXT DEFAULT '',
                    toolbar TEXT DEFAULT '',
                    custom_toolbar TEXT DEFAULT '',
                    css TEXT DEFAULT '',
                    custom_styles TEXT DEFAULT '',
                    maxlength INTEGER DEFAULT 0,
                    height INTEGER DEFAULT 0,
                    width INTEGER DEFAULT 0,
                    k_group TEXT DEFAULT '',
                    collapsed INTEGER DEFAULT -1,
                    assoc_field TEXT DEFAULT '',
                    crop INTEGER DEFAULT 0,
                    enforce_max INTEGER DEFAULT 1,
                    quality INTEGER DEFAULT 80,
                    show_preview INTEGER DEFAULT 0,
                    preview_width INTEGER DEFAULT 0,
                    preview_height INTEGER DEFAULT 0,
                    no_xss_check INTEGER DEFAULT 0,
                    rtl INTEGER DEFAULT 0,
                    body_id TEXT DEFAULT '',
                    body_class TEXT DEFAULT '',
                    disable_uploader INTEGER DEFAULT 0,
                    _html TEXT DEFAULT '',
                    dynamic TEXT DEFAULT '',
                    custom_params TEXT DEFAULT '',
                    searchable INTEGER DEFAULT 1,
                    class TEXT DEFAULT '',
                    not_active TEXT DEFAULT '',
                    udf INTEGER DEFAULT 0,
                    schema_info TEXT DEFAULT ''
                )",
                "CREATE TABLE IF NOT EXISTS `{$prefix}couch_folders` (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    pid INTEGER DEFAULT -1,
                    template_id INTEGER NOT NULL,
                    name TEXT NOT NULL,
                    title TEXT DEFAULT '',
                    k_desc TEXT DEFAULT '',
                    image TEXT DEFAULT '',
                    access_level INTEGER DEFAULT 0,
                    weight INTEGER DEFAULT 0
                )",
                "CREATE TABLE IF NOT EXISTS `{$prefix}couch_fulltext` (
                    page_id INTEGER PRIMARY KEY,
                    title TEXT DEFAULT '',
                    content TEXT DEFAULT ''
                )",
                "CREATE TABLE IF NOT EXISTS `{$prefix}couch_levels` (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    name TEXT NOT NULL,
                    title TEXT DEFAULT '',
                    k_level INTEGER DEFAULT 0,
                    disabled INTEGER DEFAULT 0
                )",
                "CREATE TABLE IF NOT EXISTS `{$prefix}couch_pages` (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    template_id INTEGER NOT NULL,
                    parent_id INTEGER DEFAULT 0,
                    page_title TEXT DEFAULT '',
                    page_name TEXT DEFAULT '',
                    creation_date TEXT DEFAULT '',
                    modification_date TEXT DEFAULT '',
                    publish_date TEXT DEFAULT '',
                    status INTEGER DEFAULT 0,
                    is_master INTEGER DEFAULT 0,
                    page_folder_id INTEGER DEFAULT -1,
                    access_level INTEGER DEFAULT 0,
                    comments_count INTEGER DEFAULT 0,
                    comments_open INTEGER DEFAULT 1,
                    nested_parent_id INTEGER DEFAULT -1,
                    weight INTEGER DEFAULT 0,
                    show_in_menu INTEGER DEFAULT 1,
                    menu_text TEXT DEFAULT '',
                    is_pointer INTEGER DEFAULT 0,
                    pointer_link TEXT DEFAULT '',
                    pointer_link_detail TEXT DEFAULT '',
                    open_external INTEGER DEFAULT 0,
                    masquerades INTEGER DEFAULT 0,
                    strict_matching INTEGER DEFAULT 0,
                    file_name TEXT DEFAULT '',
                    file_ext TEXT DEFAULT '',
                    file_size INTEGER DEFAULT 0,
                    file_meta TEXT DEFAULT '',
                    creation_IP TEXT DEFAULT '',
                    k_order INTEGER DEFAULT 0,
                    ref_count INTEGER DEFAULT 1
                )",
                "CREATE TABLE IF NOT EXISTS `{$prefix}couch_settings` (
                    k_key TEXT PRIMARY KEY,
                    k_value TEXT DEFAULT ''
                )",
                "CREATE TABLE IF NOT EXISTS `{$prefix}couch_templates` (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    name TEXT NOT NULL,
                    description TEXT DEFAULT '',
                    clonable INTEGER DEFAULT 0,
                    executable INTEGER DEFAULT 1,
                    title TEXT DEFAULT '',
                    access_level INTEGER DEFAULT 0,
                    commentable INTEGER DEFAULT 0,
                    hidden INTEGER DEFAULT 0,
                    k_order INTEGER DEFAULT 0,
                    dynamic_folders INTEGER DEFAULT 0,
                    nested_pages INTEGER DEFAULT 0,
                    gallery INTEGER DEFAULT 0,
                    handler TEXT DEFAULT '',
                    custom_params TEXT DEFAULT '',
                    type TEXT DEFAULT '',
                    config_list TEXT DEFAULT '',
                    config_form TEXT DEFAULT '',
                    parent TEXT DEFAULT '',
                    icon TEXT DEFAULT '',
                    deleted INTEGER DEFAULT 0,
                    has_globals INTEGER DEFAULT 0
                )",
                "CREATE TABLE IF NOT EXISTS `{$prefix}couch_users` (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    name TEXT NOT NULL,
                    title TEXT DEFAULT '',
                    password TEXT NOT NULL,
                    email TEXT NOT NULL,
                    activation_key TEXT DEFAULT '',
                    password_reset_key TEXT DEFAULT '',
                    registration_date TEXT DEFAULT '',
                    access_level INTEGER DEFAULT 0,
                    disabled INTEGER DEFAULT 0,
                    system INTEGER DEFAULT 0,
                    last_failed INTEGER DEFAULT 0,
                    failed_logins INTEGER DEFAULT 0
                )",
                "CREATE TABLE IF NOT EXISTS `{$prefix}couch_relations` (
                    pid INTEGER NOT NULL,
                    fid INTEGER NOT NULL,
                    cid INTEGER NOT NULL,
                    weight INTEGER DEFAULT 0,
                    PRIMARY KEY (pid, fid, cid)
                )",
                "CREATE TABLE IF NOT EXISTS `{$prefix}couch_attachments` (
                    attach_id INTEGER PRIMARY KEY AUTOINCREMENT,
                    file_real_name TEXT DEFAULT '',
                    file_disk_name TEXT DEFAULT '',
                    file_extension TEXT DEFAULT '',
                    file_size INTEGER DEFAULT 0,
                    is_orphan INTEGER DEFAULT 1,
                    hit_count INTEGER DEFAULT 0,
                    file_time INTEGER DEFAULT 0,
                    creation_ip TEXT DEFAULT ''
                )",
                "CREATE TABLE IF NOT EXISTS `{$prefix}couch_sub_templates` (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    template_id INTEGER NOT NULL,
                    sub_template_id INTEGER NOT NULL,
                    field_id INTEGER NOT NULL,
                    is_stub INTEGER,
                    filter_type TEXT
                )",
            ];

            foreach ($ddls as $ddl) {
                $pdo->exec($ddl);
            }

            $countStmt = $pdo->query("SELECT COUNT(*) FROM `{$prefix}couch_levels`");
            $existingLevels = $countStmt !== false ? (int) $countStmt->fetchColumn() : 0;
            if ($existingLevels === 0) {
                $stmt = $pdo->prepare("INSERT INTO `{$prefix}couch_levels` (id, name, title, k_level, disabled) VALUES (?, ?, ?, ?, 0)");
                foreach ([
                    [1, 'superadmin', 'Super Admin', 10],
                    [2, 'admin', 'Administrator', 7],
                    [3, 'authenticated_user_special', 'Authenticated User (Special)', 4],
                    [4, 'authenitcated_user', 'Authenticated User', 2],
                    [5, 'unauthenticated_user', 'Everybody', 0],
                ] as $lvl) {
                    $stmt->execute($lvl);
                }
            }
        });
    }

    /**
     * Exports legacy SQLite tables as structured JSON array for safe backup (replacing eval-prone SQL dumps).
     *
     * @param list<string> $tables
     * @return array<string, list<array<string, mixed>>>
     */
    public function exportTables(array $tables): array
    {
        $pdo = $this->ensurePdo();
        $snapshot = [];

        foreach ($tables as $tbl) {
            if (!$this->is_table_exists($tbl)) {
                continue;
            }
            $stmt = $pdo->query('SELECT * FROM "' . str_replace('"', '""', $tbl) . '"');
            $rows = [];
            if ($stmt !== false) {
                while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
                    if (is_array($row)) {
                        $rows[] = $row;
                    }
                }
            }
            $snapshot[$tbl] = $rows;
        }

        return $snapshot;
    }

    /**
     * Restores structured JSON table snapshot atomically.
     *
     * @param array<string, list<array<string, mixed>>> $snapshot
     */
    public function restoreTables(array $snapshot): void
    {
        $this->connection->transaction(function (PDO $pdo) use ($snapshot): void {
            foreach ($snapshot as $tbl => $rows) {
                if (!$this->is_table_exists($tbl)) {
                    continue;
                }
                $quotedTbl = '"' . str_replace('"', '""', $tbl) . '"';
                $pdo->exec('DELETE FROM ' . $quotedTbl);

                foreach ($rows as $row) {
                    if ($row === []) {
                        continue;
                    }
                    $cols = array_keys($row);
                    $quotedCols = array_map(static fn(string $c): string => '"' . str_replace('"', '""', $c) . '"', $cols);
                    $placeholders = array_fill(0, count($cols), '?');
                    $sql = 'INSERT INTO ' . $quotedTbl . ' (' . implode(', ', $quotedCols) . ') VALUES (' . implode(', ', $placeholders) . ')';
                    $stmt = $pdo->prepare($sql);
                    $stmt->execute(array_values($row));
                }
            }
        });
    }

    private function ensurePdo(): PDO
    {
        $pdo = $this->connection->pdo();
        $this->registerMysqlCompatibilityFunctions($pdo);
        $this->conn = $pdo;

        return $pdo;
    }

    private function registerMysqlCompatibilityFunctions(PDO $pdo): void
    {
        static $registered = [];
        $hash = spl_object_id($pdo);
        if (isset($registered[$hash])) {
            return;
        }
        $registered[$hash] = true;

        if (!$pdo instanceof \Pdo\Sqlite) {
            return;
        }

        $pdo->createFunction('CONCAT', static fn(mixed ...$parts): string => implode('', array_map(static fn(mixed $p): string => is_scalar($p) ? (string) $p : '', $parts)));
        $pdo->createFunction('NOW', static fn(): string => gmdate('Y-m-d H:i:s'), 0);
        $pdo->createFunction('UNIX_TIMESTAMP', static fn(?string $dt = null): int => $dt !== null && $dt !== '' ? (int) strtotime($dt) : time());
        $pdo->createFunction('FROM_UNIXTIME', static fn(int $ts, string $fmt = 'Y-m-d H:i:s'): string => gmdate('Y-m-d H:i:s', $ts));
        $pdo->createFunction('TRUNCATE', static fn(mixed $num, int $decimals = 0): float => is_numeric($num) ? floor((float) $num * (10 ** $decimals)) / (10 ** $decimals) : 0.0, 2);
        $pdo->createFunction('IF', static fn(mixed $cond, mixed $thenVal, mixed $elseVal): mixed => (bool) $cond ? $thenVal : $elseVal, 3);
        $pdo->createFunction('RAND', static fn(): float => random_int(0, 1_000_000) / 1_000_000.0, 0);
    }

    private function translateSql(string $sql, bool &$hadFoundRowsCalc = false): string
    {
        $hadFoundRowsCalc = false;

        // Translate MySQL SQL_CALC_FOUND_ROWS
        if (stripos($sql, 'SQL_CALC_FOUND_ROWS') !== false) {
            $hadFoundRowsCalc = true;
            $sql = (string) preg_replace('/\bSQL_CALC_FOUND_ROWS\b\s*/i', '', $sql);
        }

        // Convert legacy \' escapes inside string literals to SQLite '' safely when needed
        $sql = str_replace("\\'", "''", $sql);

        // SHOW TABLES LIKE 'name' -> sqlite_master query
        if (preg_match('/^\s*SHOW\s+TABLES\s+LIKE\s+[\'"]([^\'"]+)[\'"]\s*;?$/i', $sql, $m) === 1) {
            $tbl = str_replace("'", "''", $m[1]);

            return "SELECT name FROM sqlite_master WHERE type='table' AND name='{$tbl}'";
        }

        // SHOW TABLES -> list all sqlite tables
        if (preg_match('/^\s*SHOW\s+TABLES(\s+FROM\s+\S+)?\s*;?$/i', $sql) === 1) {
            return "SELECT name FROM sqlite_master WHERE type='table'";
        }

        // Translate MySQL LIMIT offset, count -> LIMIT count OFFSET offset
        $sql = (string) preg_replace('/\bLIMIT\s+(\d+)\s*,\s*(\d+)/i', 'LIMIT $2 OFFSET $1', $sql);

        // Translate MySQL ORDER BY FIELD(...) / RAND() -> RANDOM()
        $sql = (string) preg_replace('/\bRAND\s*\(\s*\)/i', 'RANDOM()', $sql);

        // Strip MySQL row-locking clauses (SQLite serializes writes at the transaction level)
        $sql = (string) preg_replace('/\s+(?:FOR\s+UPDATE|LOCK\s+IN\s+SHARE\s+MODE)\s*;?\s*$/i', '', $sql);

        // Translate MySQL MATCH(cols) AGAINST ('...' [IN BOOLEAN/NATURAL LANGUAGE MODE]) into SQLite LIKE scoring
        if (stripos($sql, 'AGAINST') !== false) {
            $sql = $this->translateMatchAgainst($sql);
        }

        // Translate MySQL UPDATE t1 alias1 INNER JOIN t2 alias2 ON (cond) SET alias1.col = expr WHERE ...
        if (preg_match('/^\s*UPDATE\s+([A-Za-z0-9_`]+)\s+([A-Za-z0-9_]+)\s+INNER\s+JOIN\s+([A-Za-z0-9_`]+)\s+([A-Za-z0-9_]+)\s+ON\s*\(([^)]+)\)\s+SET\s+(.+?)\s+WHERE\s+(.+)$/is', $sql, $m) === 1) {
            $t1 = $m[1];
            $a1 = $m[2];
            $t2 = $m[3];
            $a2 = $m[4];
            $on = $m[5];
            $set = preg_replace('/\b' . preg_quote($a1, '/') . '\./i', '', $m[6]) ?? $m[6];
            $set = preg_replace('/\b' . preg_quote($a2, '/') . '\./i', '', $set) ?? $set;
            $onRewritten = preg_replace('/\b' . preg_quote($a1, '/') . '\./i', $t1 . '.', $on) ?? $on;
            $whereRewritten = preg_replace('/\b' . preg_quote($a1, '/') . '\./i', $t1 . '.', $m[7]) ?? $m[7];

            return "UPDATE {$t1} SET {$set} WHERE EXISTS (SELECT 1 FROM {$t2} {$a2} WHERE ({$onRewritten}) AND ({$whereRewritten}))";
        }

        return $sql;
    }

    private function translateMatchAgainst(string $sql): string
    {
        return (string) preg_replace_callback(
            '/\bMATCH\s*\(\s*([^)]+?)\s*\)\s*AGAINST\s*\(\s*\'((?:[^\']|\'\')*)\'(?:\s+IN\s+(?:BOOLEAN|NATURAL\s+LANGUAGE)\s+MODE(?:\s+WITH\s+QUERY\s+EXPANSION)?)?(?:\s+WITH\s+QUERY\s+EXPANSION)?\s*\)/i',
            static function (array $m): string {
                $rawCols = array_values(array_filter(array_map(trim(...), explode(',', $m[1]))));
                if ($rawCols === []) {
                    return '0.0';
                }

                $rawQuery = str_replace("''", "'", $m[2]);
                $tokens = preg_split('/\s+/', trim($rawQuery));
                if ($tokens === false) {
                    return '0.0';
                }

                $termConds = [];
                foreach ($tokens as $tok) {
                    if ($tok === '' || str_starts_with($tok, '-')) {
                        continue;
                    }
                    $term = trim($tok, '+~<>()*"');
                    if ($term === '') {
                        continue;
                    }
                    $escaped = str_replace(['\\', '%', '_', "'"], ['\\\\', '\\%', '\\_', "''"], mb_strtolower($term, 'UTF-8'));
                    $colConds = [];
                    foreach ($rawCols as $col) {
                        $colConds[] = "LOWER(COALESCE({$col}, '')) LIKE '%{$escaped}%' ESCAPE '\\'";
                    }
                    $termConds[] = '(' . implode(' OR ', $colConds) . ')';
                }

                if ($termConds === []) {
                    return '0.0';
                }

                return '(CASE WHEN (' . implode(' AND ', $termConds) . ') THEN 1.0 ELSE 0.0 END)';
            },
            $sql,
        );
    }
}
