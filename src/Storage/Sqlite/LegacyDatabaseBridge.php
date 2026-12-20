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

    private ?PDO $functionsRegisteredOn = null;

    /** @var array<string, array<string, array{type: string, pk: bool}>> */
    private array $columnInfo = [];

    /**
     * Per-statement state of the seeded RAND(n) emulation. Kept in its own object so the SQLite
     * callback does not have to capture $this (which would create a PDO <-> bridge reference cycle).
     *
     * @var \ArrayObject<int, int>
     */
    private readonly \ArrayObject $randState;

    private readonly SqliteConnection $connection;

    private readonly string $lockDir;

    /** @var array<string, resource> */
    private array $locks = [];

    public function __construct(
        ?string $sqlitePath = null,
        ?SqliteConnection $connection = null,
    ) {
        /** @var \ArrayObject<int, int> $randState */
        $randState = new \ArrayObject();
        $this->randState = $randState;
        $resolvedPath = $sqlitePath;
        if ($connection instanceof SqliteConnection) {
            $this->connection = $connection;
            $resolvedPath ??= $connection->databasePath();
        } else {
            $defaultPath = dirname(__DIR__, 3) . '/storage/database/couch.sqlite';
            $resolvedPath ??= $defaultPath;
            $this->connection = new SqliteConnection($resolvedPath);
        }

        if ($resolvedPath === ':memory:') {
            $this->lockDir = sys_get_temp_dir() . '/couchcms_locks_' . bin2hex(random_bytes(4));
        } else {
            // Default layout keeps the database in storage/database/ and locks in storage/locks/;
            // a custom database location gets its lock directory right next to the database file.
            $dbDir = dirname($resolvedPath);
            $this->lockDir = basename($dbDir) === 'database' ? dirname($dbDir) . '/locks' : $dbDir . '/locks';
        }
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
        $this->randState->exchangeArray([]);
        $stmt = $pdo->prepare($rewritten);
        $stmt->execute();

        if ($this->debug) {
            $this->query_time += (microtime(true) - $t);
        }

        if ($hadFoundRowsCalc) {
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $this->lastFoundRows = $this->countWithoutLimit($pdo, $rewritten, count($rows));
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

        $rows = $this->fetchAssoc($sql);
        ++$this->selects;

        return $rows;
    }

    /**
     * Runs a raw SELECT. With $key given, the rows are indexed by that column (legacy KDB behaviour).
     *
     * @return array<int|string, array<string, mixed>>
     */
    public function raw_select(string $sql, mixed $key = ''): array
    {
        $rows = $this->fetchAssoc($sql);
        ++$this->selects;

        $key = is_string($key) ? trim($key) : '';
        if ($key === '') {
            return $rows;
        }

        $keyed = [];
        foreach ($rows as $row) {
            $k = $row[$key] ?? null;
            if (is_int($k) || is_string($k)) {
                $keyed[$k] = $row;
            } elseif (is_float($k)) {
                $keyed[(string) $k] = $row;
            } else {
                $keyed[''] = $row;
            }
        }

        return $keyed;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchAssoc(string $sql): array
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
        $this->randState->exchangeArray([]);
        $stmt = $pdo->query($rewritten);
        ++$this->queries;

        if ($stmt === false) {
            return [];
        }

        $rows = [];
        while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
            if (is_array($row)) {
                /** @var array<string, mixed> $row */
                $rows[] = $row;
            }
        }

        if ($hadFoundRowsCalc) {
            $this->lastFoundRows = $this->countWithoutLimit($pdo, $rewritten, count($rows));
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
        $this->randState->exchangeArray([]);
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
            $this->lastFoundRows = $this->countWithoutLimit($pdo, $rewritten, count($rows));
        }

        return $rows;
    }

    /**
     * MySQL's FOUND_ROWS() reports the size of the result set as if no LIMIT had been given.
     */
    private function countWithoutLimit(PDO $pdo, string $rewrittenSql, int $fallback): int
    {
        $unlimited = preg_replace('/\s+LIMIT\s+\d+(?:\s+OFFSET\s+\d+)?\s*;?\s*$/i', '', $rewrittenSql);
        if (!is_string($unlimited) || $unlimited === $rewrittenSql) {
            return $fallback;
        }

        try {
            $stmt = $pdo->query('SELECT COUNT(*) FROM (' . rtrim($unlimited, "; \t\n\r") . ') AS _k_found_rows');
            $total = $stmt !== false ? $stmt->fetchColumn() : false;

            return is_numeric($total) ? (int) $total : $fallback;
        } catch (\PDOException) {
            return $fallback;
        }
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
        $info = $this->columnInfo($pdo, $tbl);
        $cols = array_keys($params);
        $placeholders = array_map(static fn(string $c): string => ':col_' . preg_replace('/[^A-Za-z0-9_]/', '_', $c), $cols);

        $sql = 'INSERT INTO ' . $tbl . ' (' . implode(', ', $cols) . ') VALUES (' . implode(', ', $placeholders) . ')';
        $stmt = $pdo->prepare($sql);
        foreach ($cols as $idx => $col) {
            $stmt->bindValue($placeholders[$idx], $this->coerceValue($params[$col], $info[strtolower($col)] ?? null));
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
        $info = $this->columnInfo($pdo, $tbl);
        $sets = [];
        $bindings = [];
        $idx = 0;

        foreach ($params as $col => $val) {
            $ph = ':u_' . $idx;
            ++$idx;
            $sets[] = $col . ' = ' . $ph;
            $bindings[$ph] = $this->coerceValue($val, $info[strtolower($col)] ?? null);
        }

        $sql = 'UPDATE ' . $tbl . ' SET ' . implode(', ', $sets);
        if (trim($clause) !== '') {
            $ignored = false;
            $sql .= ' WHERE ' . $this->translateSql($clause, $ignored);
        }

        $this->randState->exchangeArray([]);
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
        // Legacy KDB contract: a DELETE without a WHERE clause is refused, never "delete everything".
        if (trim($clause) === '') {
            return 0;
        }

        $pdo = $this->ensurePdo();
        $ignored = false;
        $sql = 'DELETE FROM ' . $tbl . ' WHERE ' . $this->translateSql($clause, $ignored);

        $this->randState->exchangeArray([]);
        $stmt = $pdo->prepare($sql);
        $stmt->execute();
        ++$this->queries;
        ++$this->deletes;
        $this->rows_affected = $stmt->rowCount();

        return $this->rows_affected;
    }

    /**
     * Declared column types of a legacy table, used to mimic MySQL's non-strict value coercion.
     *
     * @return array<string, array{type: string, pk: bool}>
     */
    private function columnInfo(PDO $pdo, string $tbl): array
    {
        $name = trim($tbl, "`\" \t\n\r");
        if (preg_match('/^[A-Za-z0-9_]+$/', $name) !== 1) {
            return [];
        }
        if (isset($this->columnInfo[$name])) {
            return $this->columnInfo[$name];
        }

        $info = [];
        $stmt = $pdo->query('PRAGMA table_info("' . $name . '")');
        if ($stmt !== false) {
            while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
                if (is_array($row) && isset($row['name']) && is_string($row['name'])) {
                    $type = isset($row['type']) && is_string($row['type']) ? strtoupper($row['type']) : '';
                    $pk = isset($row['pk']) && is_numeric($row['pk']) && (int) $row['pk'] > 0;
                    $info[strtolower($row['name'])] = ['type' => $type, 'pk' => $pk];
                }
            }
        }

        if ($info !== []) {
            $this->columnInfo[$name] = $info;
        }

        return $info;
    }

    /**
     * Legacy KDB wrote every value as a quoted string and relied on MySQL (sql_mode='') to coerce it:
     * NULL/'' became 0 in numeric columns and the zero date in DATETIME columns. SQLite would store
     * the empty string (or NULL) as-is and later comparisons such as "user_id=0" would silently miss.
     *
     * @param array{type: string, pk: bool}|null $column
     */
    private function coerceValue(mixed $val, ?array $column): mixed
    {
        if (is_bool($val)) {
            return (int) $val;
        }
        if ($val !== null && !is_scalar($val)) {
            return '';
        }
        if ($column === null) {
            return $val ?? '';
        }

        $type = $column['type'];
        $isInt = str_contains($type, 'INT');
        $isReal = !$isInt && preg_match('/REAL|FLOA|DOUB|DEC|NUMERIC/', $type) === 1;

        if ($val === null || $val === '') {
            if ($isInt && $column['pk']) {
                return null; // let SQLite assign the next rowid, like MySQL AUTO_INCREMENT does for ''/0
            }
            if ($isInt || $isReal) {
                return 0;
            }

            return str_contains($type, 'DATE') ? '0000-00-00 00:00:00' : '';
        }

        if (is_string($val) && ($isInt || $isReal) && !is_numeric($val)) {
            return $isInt ? (int) $val : (float) $val;
        }

        return $val;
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

    /**
     * Transactions nest: the outermost begin() opens the SQLite transaction, inner ones are savepoints.
     */
    public function begin(): void
    {
        $pdo = $this->ensurePdo();
        if ($this->ref > 0 && !$pdo->inTransaction()) {
            $this->ref = 0; // the transaction was ended behind our back (forced commit / rollback)
        }

        if ($this->ref === 0) {
            if (!$pdo->inTransaction()) {
                $pdo->exec('BEGIN IMMEDIATE');
            }
        } else {
            $pdo->exec('SAVEPOINT couch_sp_' . $this->ref);
        }
        ++$this->ref;
    }

    /**
     * @param mixed $force Legacy "force commit": commit everything now, whatever the nesting depth
     *                     (used right before redirects and die() calls).
     */
    public function commit(mixed $force = 0): void
    {
        $pdo = $this->ensurePdo();

        if ($force) {
            $this->ref = 0;
            if ($pdo->inTransaction()) {
                $pdo->exec('COMMIT');
            }

            return;
        }

        if ($this->ref === 0) {
            return; // unbalanced commit: nothing of ours is open
        }

        if (!$pdo->inTransaction()) {
            $this->ref = 0;

            return;
        }

        --$this->ref;
        if ($this->ref === 0) {
            $pdo->exec('COMMIT');
        } else {
            $pdo->exec('RELEASE SAVEPOINT couch_sp_' . $this->ref);
        }
    }

    /**
     * Rolls back the current nesting level only; $force rolls back the whole transaction.
     */
    public function rollback(mixed $force = 0): void
    {
        $pdo = $this->ensurePdo();

        if (!$pdo->inTransaction()) {
            $this->ref = 0;

            return;
        }

        if ($force) {
            $this->ref = 0;
            $pdo->exec('ROLLBACK');

            return;
        }

        if ($this->ref === 0) {
            return;
        }

        --$this->ref;
        if ($this->ref === 0) {
            $pdo->exec('ROLLBACK');
        } else {
            $pdo->exec('ROLLBACK TO SAVEPOINT couch_sp_' . $this->ref);
            $pdo->exec('RELEASE SAVEPOINT couch_sp_' . $this->ref);
        }
    }

    public function get_lock(string $name): int
    {
        $name = trim($name);
        if ($name === '' || isset($this->locks[$name])) {
            return 0; // legacy KDB: a lock that is already held (even by us) is "not free"
        }

        $path = $this->lockPath($name);
        for ($attempt = 0; $attempt < 3; ++$attempt) {
            $handle = $this->openLockHandle($path);
            if ($handle === null) {
                return 0;
            }

            if (!flock($handle, LOCK_EX | LOCK_NB)) {
                fclose($handle);

                return 0;
            }

            // release_lock() unlinks the file while holding the lock; make sure we did not just lock
            // an inode that has been removed (or replaced) in the meantime.
            $held = fstat($handle);
            clearstatcache(true, $path);
            $current = @stat($path);
            if ($held !== false && $current !== false && $held['ino'] === $current['ino']) {
                $this->locks[$name] = $handle;

                return 1;
            }

            flock($handle, LOCK_UN);
            fclose($handle);
        }

        return 0;
    }

    public function release_lock(string $name): int
    {
        $name = trim($name);
        if (!isset($this->locks[$name])) {
            return 0;
        }

        $handle = $this->locks[$name];
        unset($this->locks[$name]);
        // Remove the lock file before unlocking so per-IP lock names do not pile up on disk.
        @unlink($this->lockPath($name));
        @flock($handle, LOCK_UN);
        @fclose($handle);

        return 1;
    }

    public function is_free_lock(string $name): int
    {
        $name = trim($name);
        if ($name === '' || isset($this->locks[$name])) {
            return 0;
        }

        $path = $this->lockPath($name);
        clearstatcache(true, $path);
        if (!file_exists($path)) {
            return 1;
        }

        $handle = @fopen($path, 'r');
        if (!is_resource($handle)) {
            return 1;
        }

        $acquired = flock($handle, LOCK_EX | LOCK_NB);
        if ($acquired) {
            flock($handle, LOCK_UN);
        }
        fclose($handle);

        return $acquired ? 1 : 0;
    }

    private function lockPath(string $name): string
    {
        return $this->lockDir . '/' . hash('sha256', $name) . '.lock';
    }

    /**
     * @return resource|null
     */
    private function openLockHandle(string $path)
    {
        if (!is_dir($this->lockDir) && !@mkdir($this->lockDir, 0o750, true) && !is_dir($this->lockDir)) {
            return null;
        }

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
                    date DATETIME DEFAULT '0000-00-00 00:00:00',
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
                    search_value TEXT COLLATE NOCASE DEFAULT '',
                    PRIMARY KEY (page_id, field_id)
                )",
                "CREATE TABLE IF NOT EXISTS `{$prefix}couch_fields` (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    template_id INTEGER NOT NULL,
                    name TEXT COLLATE NOCASE NOT NULL,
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
                    name TEXT COLLATE NOCASE NOT NULL,
                    title TEXT COLLATE NOCASE DEFAULT '',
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
                    page_title TEXT COLLATE NOCASE DEFAULT '',
                    page_name TEXT COLLATE NOCASE DEFAULT '',
                    creation_date DATETIME DEFAULT '0000-00-00 00:00:00',
                    modification_date DATETIME DEFAULT '0000-00-00 00:00:00',
                    publish_date DATETIME DEFAULT '0000-00-00 00:00:00',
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
                    name TEXT COLLATE NOCASE NOT NULL,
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
                    name TEXT COLLATE NOCASE NOT NULL,
                    title TEXT DEFAULT '',
                    password TEXT NOT NULL,
                    email TEXT COLLATE NOCASE NOT NULL,
                    activation_key TEXT DEFAULT '',
                    password_reset_key TEXT DEFAULT '',
                    registration_date DATETIME DEFAULT '0000-00-00 00:00:00',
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

            // Indexes of the upstream MySQL schema. The unique ones are what the legacy code relies on
            // to keep user names, e-mail addresses, template names and page names unique. NOCASE mirrors
            // MySQL's case-insensitive utf8_general_ci for ASCII.
            $t = static fn(string $name): string => $prefix . 'couch_' . $name;
            $unique = [
                'fields_index03' => [$t('fields'), 'template_id, name COLLATE NOCASE'],
                'folders_Index02' => [$t('folders'), 'template_id, name COLLATE NOCASE'],
                'levels_index01' => [$t('levels'), 'k_level'],
                'pages_Index03' => [$t('pages'), 'template_id, page_name COLLATE NOCASE'],
                'templates_Index01' => [$t('templates'), 'name COLLATE NOCASE'],
                'users_email' => [$t('users'), 'email COLLATE NOCASE'],
                'users_name' => [$t('users'), 'name COLLATE NOCASE'],
                'sub_templates_pk' => [$t('sub_templates'), 'template_id, sub_template_id, field_id'],
            ];
            foreach ($unique as $idx => [$tbl, $cols]) {
                try {
                    $pdo->exec("CREATE UNIQUE INDEX IF NOT EXISTS `{$prefix}couch_{$idx}` ON `{$tbl}` ({$cols})");
                } catch (\PDOException $e) {
                    // Pre-existing duplicates: keep the site running, but make the problem visible.
                    error_log('CouchCMS: could not create unique index ' . $prefix . 'couch_' . $idx . ': ' . $e->getMessage());
                }
            }

            $plain = [
                'comments_Index01' => [$t('comments'), 'date'],
                'comments_Index02' => [$t('comments'), 'page_id, approved, date'],
                'comments_Index03' => [$t('comments'), 'tpl_id, approved, date'],
                'comments_Index04' => [$t('comments'), 'approved, date'],
                'data_numeric_Index02' => [$t('data_numeric'), 'field_id, value'],
                'data_text_Index02' => [$t('data_text'), 'field_id, search_value'],
                'fields_index01' => [$t('fields'), 'k_group, k_order, id'],
                'folders_Index01' => [$t('folders'), 'template_id, id'],
                'pages_Index01' => [$t('pages'), 'template_id, publish_date'],
                'pages_Index02' => [$t('pages'), 'template_id, page_folder_id, publish_date'],
                'pages_Index20' => [$t('pages'), 'creation_IP, creation_date'],
                'pages_index21' => [$t('pages'), 'template_id, k_order'],
                'pages_index23' => [$t('pages'), 'k_order'],
                'pages_Index24' => [$t('pages'), 'status, ref_count, modification_date'],
                'pages_index25' => [$t('pages'), 'template_id, parent_id, publish_date'],
                'pages_index26' => [$t('pages'), 'template_id, parent_id, page_name'],
                'pages_index34' => [$t('pages'), 'template_id, parent_id, page_folder_id, publish_date'],
                'pages_nested' => [$t('pages'), 'template_id, nested_parent_id, weight'],
                'users_activation_key' => [$t('users'), 'activation_key'],
                'users_password_reset_key' => [$t('users'), 'password_reset_key'],
                'users_index02' => [$t('users'), 'access_level, name'],
                'relations_Index01' => [$t('relations'), 'pid, fid, weight'],
                'relations_Index02' => [$t('relations'), 'fid, cid, weight'],
                'relations_Index03' => [$t('relations'), 'cid, fid'],
                'attachments_Index03' => [$t('attachments'), 'is_orphan, file_time'],
                'attachments_Index04' => [$t('attachments'), 'creation_ip, file_time'],
                'sub_templates_index01' => [$t('sub_templates'), 'field_id'],
            ];
            foreach ($plain as $idx => [$tbl, $cols]) {
                $pdo->exec("CREATE INDEX IF NOT EXISTS `{$prefix}couch_{$idx}` ON `{$tbl}` ({$cols})");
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
        // Keyed on the connection object itself (not spl_object_id(), which is reused once a PDO is freed).
        if ($this->functionsRegisteredOn === $pdo) {
            return;
        }
        $this->functionsRegisteredOn = $pdo;

        if (!$pdo instanceof \Pdo\Sqlite) {
            return;
        }

        $pdo->createFunction('CONCAT', static fn(mixed ...$parts): string => implode('', array_map(static fn(mixed $p): string => is_scalar($p) ? (string) $p : '', $parts)));
        $pdo->createFunction('NOW', static fn(): string => gmdate('Y-m-d H:i:s'), 0);
        $pdo->createFunction('UNIX_TIMESTAMP', static fn(?string $dt = null): int => $dt !== null && $dt !== '' ? (int) strtotime($dt) : time());
        $pdo->createFunction('FROM_UNIXTIME', static fn(int $ts, string $fmt = 'Y-m-d H:i:s'): string => gmdate('Y-m-d H:i:s', $ts));
        // MySQL TRUNCATE() cuts towards zero (TRUNCATE(-1.5, 0) = -1), it does not floor.
        $pdo->createFunction('TRUNCATE', static function (mixed $num, mixed $decimals = 0): float {
            if (!is_numeric($num)) {
                return 0.0;
            }
            $factor = 10 ** (is_numeric($decimals) ? (int) $decimals : 0);
            $scaled = (float) $num * $factor;

            return ($scaled < 0 ? ceil($scaled) : floor($scaled)) / $factor;
        }, 2);
        $pdo->createFunction('IF', static fn(mixed $cond, mixed $thenVal, mixed $elseVal): mixed => (bool) $cond ? $thenVal : $elseVal, 3);

        $datePart = static fn(int $offset, int $length): \Closure => static function (mixed $date) use ($offset, $length): ?int {
            if (!is_string($date) || preg_match('/^\d{4}-\d{2}-\d{2}/', $date) !== 1) {
                return null;
            }

            return (int) substr($date, $offset, $length);
        };
        $pdo->createFunction('YEAR', $datePart(0, 4), 1);
        $pdo->createFunction('MONTH', $datePart(5, 2), 1);
        $pdo->createFunction('DAY', $datePart(8, 2), 1);
        $pdo->createFunction('DAYOFMONTH', $datePart(8, 2), 1);

        // RAND() is random; RAND(seed) yields the same sequence for the same seed on every statement,
        // which is what keeps "orderby='random'" stable across paginated requests.
        $randState = $this->randState;
        $pdo->createFunction('RAND', static function (mixed ...$args) use ($randState): float {
            if ($args === [] || !is_numeric($args[0])) {
                return random_int(0, 2_147_483_646) / 2_147_483_647;
            }
            $seed = (int) $args[0];
            $state = $randState[$seed] ?? ($seed & 0x7FFFFFFF);
            $state = ($state * 1_103_515_245 + 12_345) & 0x7FFFFFFF;
            $randState[$seed] = $state;

            return $state / 2_147_483_648;
        });

        // Unicode-aware lower-casing: SQLite's built-in LOWER() and LIKE only fold ASCII, so "über"
        // would never match "Über".
        $pdo->createFunction('K_LOWER', static fn(mixed $v): string => is_scalar($v) ? mb_strtolower((string) $v, 'UTF-8') : '', 1);

        // Full-text search (MATCH ... AGAINST), see translateMatchAgainst()
        $fullText = new FullTextSearch();
        $string = static fn(mixed $v): string => is_scalar($v) ? (string) $v : '';
        $pdo->createFunction('K_FT_BOOL', static fn(mixed $text, mixed $query): float => $fullText->matchesBoolean($string($text), $string($query)) ? 1.0 : 0.0, 2);
        $pdo->createFunction(
            'K_FT_SCORE',
            static fn(mixed $text, mixed $query, mixed $statistics): float => $fullText->relevance($string($text), $string($query), is_string($statistics) ? $statistics : null),
            3,
        );
        $pdo->createAggregate(
            'K_FT_STATS',
            static function (mixed $state, int $row, mixed $text, mixed $query) use ($fullText, $string): array {
                /** @var array{rows: int, with: array<string, int>}|null $state */
                return $fullText->collect($state, $string($text), $string($query));
            },
            static fn(mixed $state, int $rows): string => json_encode(is_array($state) ? $state : ['rows' => 0, 'with' => []], JSON_THROW_ON_ERROR),
            2,
        );

        $like = static function (mixed $pattern, mixed $subject, mixed $escape = null): ?int {
            if ($pattern === null || $subject === null) {
                return null;
            }
            $pattern = is_scalar($pattern) ? (string) $pattern : '';
            $subject = is_scalar($subject) ? (string) $subject : '';
            $esc = is_string($escape) && $escape !== '' ? $escape : null;

            /** @var array<string, string> $cache */
            static $cache = [];
            $cacheKey = ($esc ?? '') . "\0" . $pattern;
            if (!isset($cache[$cacheKey])) {
                $chars = preg_split('//u', $pattern, -1, PREG_SPLIT_NO_EMPTY);
                if ($chars === false) {
                    $chars = str_split($pattern);
                }
                $regex = '';
                $count = count($chars);
                for ($i = 0; $i < $count; ++$i) {
                    $ch = $chars[$i];
                    if ($esc !== null && $ch === $esc && $i + 1 < $count) {
                        $regex .= preg_quote($chars[++$i], '/');
                    } elseif ($ch === '%') {
                        $regex .= '.*';
                    } elseif ($ch === '_') {
                        $regex .= '.';
                    } else {
                        $regex .= preg_quote($ch, '/');
                    }
                }
                if (count($cache) > 256) {
                    $cache = [];
                }
                $cache[$cacheKey] = $regex;
            }

            $matched = @preg_match('/^' . $cache[$cacheKey] . '$/isu', $subject);
            if ($matched === false) {
                // Invalid UTF-8 somewhere: fall back to byte-wise, ASCII case-insensitive matching.
                $matched = @preg_match('/^' . $cache[$cacheKey] . '$/is', $subject);
            }

            return $matched === 1 ? 1 : 0;
        };
        $pdo->createFunction('like', $like, 2);
        $pdo->createFunction('like', $like, 3);
    }

    /**
     * Translates the MySQL dialect emitted by the legacy code into SQLite.
     *
     * Every rewrite runs on a copy of the statement in which string literals, quoted identifiers and
     * comments have been replaced by opaque tokens, so data inside a literal can never be mistaken
     * for (or turned into) SQL syntax.
     */
    private function translateSql(string $sql, bool &$hadFoundRowsCalc = false): string
    {
        $hadFoundRowsCalc = false;

        // MySQL "# comment" lines in front of a statement (used by some addons to label queries)
        $sql = preg_replace('/\A(?:\s*#[^\n]*(?:\n|\z))+/', '', $sql) ?? $sql;

        /** @var array<string, string> $literals */
        $literals = [];
        $sql = $this->maskLiterals($sql, $literals);

        // Translate MySQL SQL_CALC_FOUND_ROWS
        if (stripos($sql, 'SQL_CALC_FOUND_ROWS') !== false) {
            $hadFoundRowsCalc = true;
            $sql = (string) preg_replace('/\bSQL_CALC_FOUND_ROWS\b\s*/i', '', $sql);
        }

        // SHOW TABLES LIKE 'name' -> sqlite_master query
        if (preg_match('/^\s*SHOW\s+TABLES\s+LIKE\s+(\x00\d+\x00)\s*;?$/i', $sql, $m) === 1) {
            $tbl = str_replace("'", "''", $this->literalValue($literals[$m[1]] ?? "''"));

            return "SELECT name FROM sqlite_master WHERE type='table' AND name='{$tbl}'";
        }

        // SHOW TABLES -> list all sqlite tables
        if (preg_match('/^\s*SHOW\s+TABLES(\s+FROM\s+\S+)?\s*;?$/i', $sql) === 1) {
            return "SELECT name FROM sqlite_master WHERE type='table'";
        }

        // Translate MySQL LIMIT offset, count -> LIMIT count OFFSET offset
        $sql = (string) preg_replace('/\bLIMIT\s+(\d+)\s*,\s*(\d+)/i', 'LIMIT $2 OFFSET $1', $sql);

        // MySQL ISNULL(expr) -> (expr IS NULL); in SQLite ISNULL is a postfix operator, not a function.
        $sql = (string) preg_replace('/\bISNULL\s*\(\s*([A-Za-z0-9_.\x00]+)\s*\)/i', '($1 IS NULL)', $sql);

        // In MySQL (without PIPES_AS_CONCAT) "||" is a synonym for OR; in SQLite it concatenates strings.
        $sql = str_replace('||', ' OR ', $sql);

        // Strip MySQL row-locking clauses (SQLite serializes writes at the transaction level)
        $sql = (string) preg_replace('/\s+(?:FOR\s+UPDATE|LOCK\s+IN\s+SHARE\s+MODE)\s*;?\s*$/i', '', $sql);

        // Translate MySQL MATCH(cols) AGAINST ('...' [IN BOOLEAN/NATURAL LANGUAGE MODE]) into a term scan
        if (stripos($sql, 'AGAINST') !== false) {
            $sql = $this->translateMatchAgainst($sql, $literals);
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

            $sql = "UPDATE {$t1} SET {$set} WHERE EXISTS (SELECT 1 FROM {$t2} {$a2} WHERE ({$onRewritten}) AND ({$whereRewritten}))";
        }

        return $literals === [] ? $sql : strtr($sql, $literals);
    }

    /**
     * Replaces every string literal, quoted identifier and comment with a "\0<n>\0" token.
     * Mirrors SQLite's own lexer: quotes are escaped by doubling, a backslash has no special meaning.
     *
     * @param array<string, string> $literals token => original text (filled by reference)
     */
    private function maskLiterals(string $sql, array &$literals): string
    {
        $sql = str_replace("\0", '', $sql);
        $len = strlen($sql);
        $out = '';
        $i = 0;

        while ($i < $len) {
            $ch = $sql[$i];

            if ($ch === "'" || $ch === '"' || $ch === '`') {
                $j = $i + 1;
                while ($j < $len) {
                    if ($sql[$j] === $ch) {
                        if ($j + 1 < $len && $sql[$j + 1] === $ch) {
                            $j += 2;
                            continue;
                        }
                        break;
                    }
                    ++$j;
                }
                $end = $j < $len ? $j + 1 : $len; // an unterminated literal runs to the end of the statement
            } elseif ($ch === '-' && $i + 1 < $len && $sql[$i + 1] === '-') {
                $nl = strpos($sql, "\n", $i);
                $end = $nl === false ? $len : $nl;
            } elseif ($ch === '/' && $i + 1 < $len && $sql[$i + 1] === '*') {
                $close = strpos($sql, '*/', $i + 2);
                $end = $close === false ? $len : $close + 2;
            } else {
                $out .= $ch;
                ++$i;
                continue;
            }

            $text = substr($sql, $i, $end - $i);
            if ($ch === '"') {
                // In MySQL "..." is a string literal. SQLite reads it as an identifier first and only
                // falls back to a string when its legacy double-quoted-string option is compiled in.
                $text = "'" . str_replace("'", "''", $this->literalValue($text)) . "'";
            }

            $token = "\0" . count($literals) . "\0";
            $literals[$token] = $text;
            $out .= $token;
            $i = $end;
        }

        return $out;
    }

    /**
     * Unquoted content of a masked '...' or "..." literal.
     */
    private function literalValue(string $literal): string
    {
        if (strlen($literal) < 2) {
            return '';
        }
        $quote = $literal[0];
        if ($quote !== "'" && $quote !== '"') {
            return $literal;
        }
        $inner = substr($literal, 1, str_ends_with($literal, $quote) ? -1 : null);

        return str_replace($quote . $quote, $quote, $inner);
    }

    /**
     * MATCH (cols) AGAINST ('...' [IN BOOLEAN MODE]) becomes a call of the full-text functions registered
     * on the connection (see FullTextSearch): boolean mode yields 1 or 0, natural language mode the relevance.
     *
     * @param array<string, string> $literals
     */
    private function translateMatchAgainst(string $sql, array $literals): string
    {
        return (string) preg_replace_callback(
            '/\bMATCH\s*\(\s*([^)]+?)\s*\)\s*AGAINST\s*\(\s*(\x00\d+\x00)(\s+IN\s+(?:BOOLEAN|NATURAL\s+LANGUAGE)\s+MODE)?(?:\s+WITH\s+QUERY\s+EXPANSION)?\s*\)/i',
            function (array $m) use ($literals, $sql): string {
                $columns = array_values(array_filter(array_map(trim(...), explode(',', $m[1])), static fn(string $c): bool => $c !== ''));
                if ($columns === [] || !isset($literals[$m[2]])) {
                    return '0.0';
                }
                foreach ($columns as $column) {
                    if (preg_match('/^[A-Za-z0-9_.]+$/', $column) !== 1) {
                        return '0.0';
                    }
                }

                $text = static fn(array $cols): string => implode(" || ' ' || ", array_map(static fn(string $c): string => "COALESCE({$c}, '')", $cols));

                if (stripos($m[3] ?? '', 'BOOLEAN') !== false) {
                    return 'K_FT_BOOL(' . $text($columns) . ', ' . $m[2] . ')';
                }

                // How rare each word is in the table as a whole goes into the relevance: gathered by an
                // uncorrelated sub-select, which SQLite evaluates once per statement.
                $table = $this->tableOfColumn($sql, $columns[0]);
                $statistics = 'NULL';
                if ($table !== null) {
                    $bare = array_map(static fn(string $c): string => str_contains($c, '.') ? substr($c, (int) strrpos($c, '.') + 1) : $c, $columns);
                    $statistics = '(SELECT K_FT_STATS(' . $text($bare) . ', ' . $m[2] . ') FROM ' . $table . ')';
                }

                return 'K_FT_SCORE(' . $text($columns) . ', ' . $m[2] . ', ' . $statistics . ')';
            },
            $sql,
        );
    }

    /**
     * The table a column of the statement belongs to: the one aliased by the column's prefix
     * ("cf.content" => "FROM couch_fulltext cf"), or the first table of the statement.
     */
    private function tableOfColumn(string $sql, string $column): ?string
    {
        if (!str_contains($column, '.')) {
            return preg_match('/\bFROM\s+([A-Za-z0-9_]+)/i', $sql, $m) === 1 ? $m[1] : null;
        }

        $prefix = preg_quote(substr($column, 0, (int) strrpos($column, '.')), '/');
        if (preg_match('/\b(?:FROM|JOIN)\s+([A-Za-z0-9_]+)\s+(?:AS\s+)?' . $prefix . '(?![A-Za-z0-9_])/i', $sql, $m) === 1) {
            return $m[1];
        }

        return preg_match('/\b(?:FROM|JOIN)\s+(' . $prefix . ')(?![A-Za-z0-9_.])/i', $sql, $m) === 1 ? $m[1] : null;
    }
}
