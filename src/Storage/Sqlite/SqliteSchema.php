<?php

declare(strict_types=1);

namespace CouchCMS\Storage\Sqlite;

use PDO;

final readonly class SqliteSchema
{
    public function __construct(
        private SqliteConnection $connection,
    ) {}

    public function migrate(): void
    {
        $this->connection->transaction(function (PDO $pdo): void {
            $pdo->exec(<<<'SQL'
                CREATE TABLE IF NOT EXISTS settings (
                    k TEXT PRIMARY KEY,
                    v TEXT NOT NULL
                )
            SQL);

            $pdo->exec(<<<'SQL'
                CREATE TABLE IF NOT EXISTS levels (
                    id INTEGER PRIMARY KEY,
                    name TEXT NOT NULL UNIQUE,
                    title TEXT NOT NULL,
                    disabled INTEGER NOT NULL DEFAULT 0
                )
            SQL);

            $pdo->exec(<<<'SQL'
                CREATE TABLE IF NOT EXISTS users (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    name TEXT NOT NULL UNIQUE,
                    title TEXT NOT NULL,
                    password TEXT NOT NULL,
                    email TEXT NOT NULL UNIQUE,
                    activation_key TEXT NOT NULL DEFAULT '',
                    password_reset_key TEXT NOT NULL DEFAULT '',
                    access_level INTEGER NOT NULL DEFAULT 2,
                    disabled INTEGER NOT NULL DEFAULT 0,
                    registration_date TEXT,
                    failed_logins INTEGER NOT NULL DEFAULT 0,
                    last_failed INTEGER NOT NULL DEFAULT 0,
                    system INTEGER NOT NULL DEFAULT 0
                )
            SQL);

            $pdo->exec(<<<'SQL'
                CREATE TABLE IF NOT EXISTS sessions (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    user_id INTEGER NOT NULL,
                    token_hash TEXT NOT NULL UNIQUE,
                    expires_at INTEGER NOT NULL,
                    created_at INTEGER NOT NULL,
                    ip_address TEXT NOT NULL DEFAULT '',
                    user_agent TEXT NOT NULL DEFAULT '',
                    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
                )
            SQL);
            $pdo->exec('CREATE INDEX IF NOT EXISTS idx_sessions_user ON sessions(user_id)');

            $pdo->exec(<<<'SQL'
                CREATE TABLE IF NOT EXISTS throttle (
                    ip_address TEXT NOT NULL,
                    action TEXT NOT NULL,
                    attempts INTEGER NOT NULL DEFAULT 0,
                    locked_until INTEGER NOT NULL DEFAULT 0,
                    updated_at INTEGER NOT NULL,
                    PRIMARY KEY (ip_address, action)
                )
            SQL);

            $pdo->exec(<<<'SQL'
                CREATE TABLE IF NOT EXISTS templates_meta (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    name TEXT NOT NULL UNIQUE,
                    title TEXT NOT NULL DEFAULT '',
                    description TEXT NOT NULL DEFAULT '',
                    clonable INTEGER NOT NULL DEFAULT 0,
                    commentable INTEGER NOT NULL DEFAULT 0,
                    dynamic_folders INTEGER NOT NULL DEFAULT 0,
                    nested_pages INTEGER NOT NULL DEFAULT 0,
                    gallery INTEGER NOT NULL DEFAULT 0,
                    has_globals INTEGER NOT NULL DEFAULT 0,
                    hidden INTEGER NOT NULL DEFAULT 0,
                    access_level INTEGER NOT NULL DEFAULT 0,
                    sort_order INTEGER NOT NULL DEFAULT 0,
                    schema_hash TEXT NOT NULL DEFAULT ''
                )
            SQL);

            $pdo->exec(<<<'SQL'
                CREATE TABLE IF NOT EXISTS folders (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    pid INTEGER NOT NULL DEFAULT -1,
                    template_name TEXT NOT NULL,
                    name TEXT NOT NULL,
                    title TEXT NOT NULL DEFAULT '',
                    description TEXT NOT NULL DEFAULT '',
                    image TEXT NOT NULL DEFAULT '',
                    weight INTEGER NOT NULL DEFAULT 0,
                    access_level INTEGER NOT NULL DEFAULT 0,
                    UNIQUE (template_name, name)
                )
            SQL);

            $pdo->exec(<<<'SQL'
                CREATE TABLE IF NOT EXISTS pages_index (
                    id INTEGER PRIMARY KEY,
                    template_name TEXT NOT NULL,
                    slug TEXT NOT NULL,
                    title TEXT NOT NULL,
                    status TEXT NOT NULL DEFAULT 'published',
                    access_level INTEGER NOT NULL DEFAULT 0,
                    folder_path TEXT,
                    parent_id INTEGER NOT NULL DEFAULT 0,
                    is_master INTEGER NOT NULL DEFAULT 0,
                    publish_date TEXT,
                    modification_date TEXT,
                    comments_count INTEGER NOT NULL DEFAULT 0,
                    comments_open INTEGER NOT NULL DEFAULT 1,
                    file_mtime INTEGER NOT NULL DEFAULT 0,
                    file_hash TEXT NOT NULL DEFAULT '',
                    UNIQUE (template_name, slug)
                )
            SQL);
            $pdo->exec('CREATE INDEX IF NOT EXISTS idx_pages_query ON pages_index(template_name, status, access_level, publish_date)');
            $pdo->exec('CREATE INDEX IF NOT EXISTS idx_pages_folder ON pages_index(template_name, folder_path, status)');

            $pdo->exec(<<<'SQL'
                CREATE TABLE IF NOT EXISTS field_index_text (
                    page_id INTEGER NOT NULL,
                    field_name TEXT NOT NULL,
                    field_value TEXT NOT NULL DEFAULT '',
                    PRIMARY KEY (page_id, field_name),
                    FOREIGN KEY (page_id) REFERENCES pages_index(id) ON DELETE CASCADE
                )
            SQL);
            $pdo->exec('CREATE INDEX IF NOT EXISTS idx_field_text_lookup ON field_index_text(field_name, field_value)');

            $pdo->exec(<<<'SQL'
                CREATE TABLE IF NOT EXISTS field_index_numeric (
                    page_id INTEGER NOT NULL,
                    field_name TEXT NOT NULL,
                    numeric_value REAL NOT NULL DEFAULT 0,
                    PRIMARY KEY (page_id, field_name),
                    FOREIGN KEY (page_id) REFERENCES pages_index(id) ON DELETE CASCADE
                )
            SQL);
            $pdo->exec('CREATE INDEX IF NOT EXISTS idx_field_num_lookup ON field_index_numeric(field_name, numeric_value)');

            $pdo->exec(<<<'SQL'
                CREATE VIRTUAL TABLE IF NOT EXISTS pages_fts USING fts5(
                    page_id UNINDEXED,
                    template_name UNINDEXED,
                    title,
                    slug,
                    content,
                    tokenize = 'unicode61'
                )
            SQL);

            $pdo->exec(<<<'SQL'
                CREATE TABLE IF NOT EXISTS comments (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    page_id INTEGER NOT NULL,
                    tpl_name TEXT NOT NULL DEFAULT '',
                    user_id INTEGER NOT NULL DEFAULT 0,
                    author TEXT NOT NULL DEFAULT '',
                    email TEXT NOT NULL DEFAULT '',
                    link TEXT NOT NULL DEFAULT '',
                    ip_addr TEXT NOT NULL DEFAULT '',
                    date TEXT NOT NULL,
                    data TEXT NOT NULL DEFAULT '',
                    approved INTEGER NOT NULL DEFAULT 0
                )
            SQL);
            $pdo->exec('CREATE INDEX IF NOT EXISTS idx_comments_page ON comments(page_id, approved)');

            $pdo->exec(<<<'SQL'
                CREATE TABLE IF NOT EXISTS relations (
                    pid INTEGER NOT NULL,
                    fid TEXT NOT NULL,
                    cid INTEGER NOT NULL,
                    weight INTEGER NOT NULL DEFAULT 0,
                    PRIMARY KEY (pid, fid, cid)
                )
            SQL);
            $pdo->exec('CREATE INDEX IF NOT EXISTS idx_relations_reverse ON relations(cid, fid)');

            $pdo->exec(<<<'SQL'
                CREATE TABLE IF NOT EXISTS attachments (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    file_disk_name TEXT NOT NULL UNIQUE,
                    file_real_name TEXT NOT NULL,
                    file_ext TEXT NOT NULL DEFAULT '',
                    file_size INTEGER NOT NULL DEFAULT 0,
                    mime_type TEXT NOT NULL DEFAULT '',
                    is_orphan INTEGER NOT NULL DEFAULT 1,
                    hit_count INTEGER NOT NULL DEFAULT 0,
                    created_at TEXT NOT NULL
                )
            SQL);

            $pdo->exec(<<<'SQL'
                CREATE TABLE IF NOT EXISTS sub_templates (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    owner_tpl TEXT NOT NULL,
                    sub_tpl TEXT NOT NULL,
                    data_json TEXT NOT NULL DEFAULT '{}'
                )
            SQL);

            // Seed default CouchCMS user levels idempotently
            $stmt = $pdo->prepare('INSERT OR IGNORE INTO levels (id, name, title, disabled) VALUES (:id, :name, :title, 0)');
            foreach ([
                [10, 'super_admin', 'Super Admin'],
                [7, 'admin', 'Administrator'],
                [4, 'authenticated_special', 'Authenticated User (Special)'],
                [2, 'authenticated', 'Authenticated User'],
                [-1, 'anonymous', 'Unauthenticated'],
            ] as [$id, $name, $title]) {
                $stmt->execute([':id' => $id, ':name' => $name, ':title' => $title]);
            }
        });
    }
}
