<?php

declare(strict_types=1);

namespace CouchCMS\Tests\Integration;

use CouchCMS\Domain\AccessLevel;
use CouchCMS\Storage\Filesystem\ContentFileStore;
use CouchCMS\Storage\Filesystem\ContentSyncService;
use CouchCMS\Storage\Migration\MysqlToHybridMigrator;
use CouchCMS\Storage\Sqlite\LegacyDatabaseBridge;
use CouchCMS\Storage\Sqlite\SqliteConnection;
use CouchCMS\Storage\Sqlite\SqliteIndexRepository;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class MigrationAndCliTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/couchcms_mig_' . bin2hex(random_bytes(4));
        mkdir($this->tempDir . '/content', 0o750, true);
        mkdir($this->tempDir . '/out', 0o750, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);
    }

    public function testLegacyDatabaseBridgeSupportsLegacyAndAddonSqlOnSqlite(): void
    {
        $dbPath = $this->tempDir . '/legacy.sqlite';
        $bridge = new LegacyDatabaseBridge($dbPath);
        self::assertSame(1, $bridge->connect());

        $bridge->installLegacySchema();
        self::assertTrue($bridge->is_table_exists('couch_pages'));

        $bridge->insert('couch_templates', ['name' => 'news.php', 'title' => 'News', 'clonable' => 1]);
        $tplId = $bridge->last_insert_id;
        self::assertGreaterThan(0, $tplId);

        $bridge->insert('couch_pages', ['template_id' => $tplId, 'page_title' => "O'Reilly Test", 'page_name' => 'oreilly', 'status' => 1, 'ref_count' => 2]);
        $pid = $bridge->last_insert_id;

        $sanitized = $bridge->sanitize("O'Reilly Test");
        self::assertSame("O''Reilly Test", $sanitized);
        $found = $bridge->select('couch_pages', ['id', 'page_name'], "page_title='" . $sanitized . "'");
        self::assertCount(1, $found);
        self::assertSame('oreilly', $found[0]['page_name']);

        // Test Mosaic / PageBuilder UPDATE ... INNER JOIN translation + rows_affected
        $bridge->insert('couch_relations', ['pid' => 99, 'fid' => 5, 'cid' => $pid, 'weight' => 1]);
        $bridge->_query("UPDATE couch_pages p INNER JOIN couch_relations r ON (p.id = r.cid) SET p.ref_count = p.ref_count - 1 WHERE r.pid='99' AND r.fid='5'");
        self::assertSame(1, $bridge->rows_affected);

        $rows = $bridge->raw_select_rows('SELECT ref_count FROM couch_pages WHERE id=' . $pid);
        self::assertSame(1, is_numeric($rows[0][0] ?? null) ? (int) $rows[0][0] : -1);

        // Test JSON snapshot export / restore
        $snapshot = $bridge->exportTables(['couch_templates', 'couch_pages']);
        $bridge->delete('couch_pages', 'id=' . $pid);
        self::assertCount(0, $bridge->select('couch_pages', ['id'], 'id=' . $pid));

        $bridge->restoreTables($snapshot);
        self::assertCount(1, $bridge->select('couch_pages', ['id'], 'id=' . $pid));

        // Test advisory lock compatibility methods used by GC and Throttling addons
        self::assertSame(1, $bridge->is_free_lock('test_lock_a'));
        self::assertSame(1, $bridge->get_lock('test_lock_a'));
        self::assertSame(0, $bridge->is_free_lock('test_lock_a'));
        $secondBridge = new LegacyDatabaseBridge($dbPath);
        self::assertSame(0, $secondBridge->is_free_lock('test_lock_a'));
        self::assertSame(0, $secondBridge->get_lock('test_lock_a'));
        self::assertSame(1, $bridge->release_lock('test_lock_a'));
        self::assertSame(1, $secondBridge->is_free_lock('test_lock_a'));
        self::assertSame(0, $bridge->release_lock('test_lock_a'));
    }

    public function testMigratesLegacyRelationalDatabaseToHybridContentAndSqlite(): void
    {
        $srcPdo = $this->buildLegacySource($this->tempDir . '/source.sqlite');
        [$targetConn, $fileStore, $indexRepo, $migrator] = $this->makeTarget($this->tempDir . '/target.sqlite');

        $stats = $migrator->migrateFromPdo($srcPdo);

        // drafts (parent_id > 0) are not projected; every template and page is
        self::assertSame(3, $stats['templates']);
        self::assertSame(4, $stats['pages']);
        self::assertSame(2, $stats['users']);
        self::assertSame(1, $stats['comments']);
        self::assertSame(1, $stats['relations']);

        // tables missing in the source and columns unknown to the target are reported, not fatal
        $warnings = implode("\n", $stats['warnings']);
        self::assertStringContainsString('couch_sub_templates', $warnings);
        self::assertStringContainsString('couch_attachments', $warnings);
        self::assertStringContainsString('website', $warnings);
        self::assertCount(3, $stats['warnings']);

        // ids and password hashes survive unchanged
        $target = $targetConn->pdo();
        self::assertSame(
            [
                ['id' => 7, 'name' => 'root', 'password' => '$2y$10$legacyhashlegacyhashlegacyhashlegacyhashlegacyhashle', 'email' => 'root@example.test', 'access_level' => 10],
                ['id' => 9, 'name' => 'editor', 'password' => 'p$BlegacyPortableHash', 'email' => 'editor@example.test', 'access_level' => 7],
            ],
            $this->rows($target, 'SELECT id, name, password, email, access_level FROM couch_users ORDER BY id'),
        );
        self::assertSame(
            [
                ['id' => 100, 'template_id' => 1, 'page_name' => 'migrated-post', 'page_folder_id' => 5, 'parent_id' => 0],
                ['id' => 101, 'template_id' => 1, 'page_name' => 'internal-post', 'page_folder_id' => 6, 'parent_id' => 0],
                ['id' => 102, 'template_id' => 1, 'page_name' => 'draft-of-migrated-post', 'page_folder_id' => 5, 'parent_id' => 100],
                ['id' => 200, 'template_id' => 2, 'page_name' => 'secret', 'page_folder_id' => -1, 'parent_id' => 0],
                ['id' => 300, 'template_id' => 3, 'page_name' => 'tile-1', 'page_folder_id' => -1, 'parent_id' => 0],
            ],
            $this->rows($target, 'SELECT id, template_id, page_name, page_folder_id, parent_id FROM couch_pages ORDER BY id'),
        );
        self::assertSame(
            [['id' => 40, 'page_id' => 100, 'name' => 'Visitor', 'data' => 'Nice post', 'approved' => 1]],
            $this->rows($target, 'SELECT id, page_id, name, data, approved FROM couch_comments'),
        );
        self::assertSame([['n' => 3]], $this->rows($target, 'SELECT COUNT(*) AS n FROM couch_data_text'));
        self::assertSame([['n' => 1]], $this->rows($target, 'SELECT COUNT(*) AS n FROM couch_data_numeric'));

        // template metadata: commentable / hidden are carried over
        $blogSchema = $fileStore->loadSchema('blog.php');
        self::assertNotNull($blogSchema);
        self::assertTrue($blogSchema->commentable);
        self::assertTrue($blogSchema->clonable);
        self::assertFalse($blogSchema->hidden);
        self::assertTrue($blogSchema->isPubliclyListable());
        $tileSchema = $fileStore->loadSchema('tile.php');
        self::assertNotNull($tileSchema);
        self::assertTrue($tileSchema->hidden);
        self::assertFalse($tileSchema->commentable);
        self::assertFalse($tileSchema->isPubliclyListable());
        self::assertSame(7, $fileStore->loadSchema('members/area.php')?->requiredLevel);
        self::assertNull($fileStore->loadSchema('gone.php'));
        self::assertSame(
            [['name' => 'blog.php', 'commentable' => 1, 'hidden' => 0], ['name' => 'members/area.php', 'commentable' => 0, 'hidden' => 0], ['name' => 'tile.php', 'commentable' => 0, 'hidden' => 1]],
            $this->rows($target, 'SELECT name, commentable, hidden FROM templates_meta ORDER BY name'),
        );

        // pages: folder and the effective (inherited) access level
        self::assertFileExists($this->tempDir . '/content/blog.php/_schema.json');
        self::assertFileExists($this->tempDir . '/content/blog.php/migrated-post/page.json');
        self::assertFileExists($this->tempDir . '/content/blog.php/migrated-post/fields/article_body.html');
        self::assertDirectoryDoesNotExist($this->tempDir . '/content/blog.php/draft-of-migrated-post');
        self::assertFileExists($this->tempDir . '/content/members~2farea.php/secret/page.json');

        $post = $fileStore->loadPage('blog.php', 'migrated-post');
        self::assertNotNull($post);
        self::assertSame(100, $post->id);
        self::assertSame('news', $post->folderPath);
        self::assertSame(0, $post->requiredLevel);
        self::assertSame('<p>Legacy <strong>HTML</strong> migrated cleanly.</p>', $post->fields['article_body']);
        self::assertEquals(19.5, $post->fields['price']);

        self::assertSame(
            [
                ['id' => 100, 'template_name' => 'blog.php', 'slug' => 'migrated-post', 'folder_path' => 'news', 'access_level' => 0],
                ['id' => 101, 'template_name' => 'blog.php', 'slug' => 'internal-post', 'folder_path' => 'internal', 'access_level' => 4],
                ['id' => 200, 'template_name' => 'members/area.php', 'slug' => 'secret', 'folder_path' => null, 'access_level' => 7],
                ['id' => 300, 'template_name' => 'tile.php', 'slug' => 'tile-1', 'folder_path' => null, 'access_level' => 0],
            ],
            $this->rows($target, 'SELECT id, template_name, slug, folder_path, access_level FROM pages_index ORDER BY id'),
        );

        $hits = $indexRepo->searchPages('migrated cleanly', 'blog.php', AccessLevel::Anonymous->value);
        self::assertCount(1, $hits);
        self::assertSame('migrated-post', $hits[0]['slug']);
        self::assertSame(1, $indexRepo->aggregate('count', 'blog.php', null, AccessLevel::Anonymous->value));
        self::assertSame(0, $indexRepo->aggregate('count', 'members/area.php', null, AccessLevel::AuthenticatedSpecial->value));
        self::assertSame(1, $indexRepo->aggregate('count', 'members/area.php', null, AccessLevel::Admin->value));
    }

    public function testMigrationRefusesToOverwriteDataUnlessForcedAndCleansUpOnRerun(): void
    {
        $srcPdo = $this->buildLegacySource($this->tempDir . '/source.sqlite');
        [$targetConn, , $indexRepo, $migrator] = $this->makeTarget($this->tempDir . '/target.sqlite');
        self::assertSame(4, $migrator->migrateFromPdo($srcPdo)['pages']);

        // the target is in use now
        try {
            $ignored = $migrator->migrateFromPdo($srcPdo);
            self::fail('A populated target must not be overwritten silently: ' . $ignored['pages']);
        } catch (RuntimeException $e) {
            self::assertStringContainsString('--force', $e->getMessage());
        }

        // source changed in the meantime: a page was renamed, one was removed
        $srcPdo->exec("UPDATE couch_pages SET page_name = 'renamed-post' WHERE id = 100");
        $srcPdo->exec('DELETE FROM couch_pages WHERE id = 300');
        $srcPdo->exec('DELETE FROM couch_templates WHERE id = 3');
        // a relation that only exists in the target must not survive either
        $targetConn->pdo()->exec('INSERT INTO couch_relations (pid, fid, cid, weight) VALUES (1, 2, 3, 0)');

        $stats = $migrator->migrateFromPdo($srcPdo, '', true);

        self::assertSame(2, $stats['templates']);
        self::assertSame(3, $stats['pages']);
        self::assertSame(1, $stats['relations']);
        self::assertDirectoryDoesNotExist($this->tempDir . '/content/blog.php/migrated-post');
        self::assertFileExists($this->tempDir . '/content/blog.php/renamed-post/page.json');
        self::assertDirectoryDoesNotExist($this->tempDir . '/content/tile.php');
        self::assertSame(
            [['id' => 100, 'slug' => 'renamed-post'], ['id' => 101, 'slug' => 'internal-post'], ['id' => 200, 'slug' => 'secret']],
            $this->rows($targetConn->pdo(), 'SELECT id, slug FROM pages_index ORDER BY id'),
        );
        self::assertSame(0, $indexRepo->aggregate('count', 'tile.php', null, AccessLevel::SuperAdmin->value));

        // the projection can be regenerated from the tables at any time (content:rebuild)
        $this->removeDirectory($this->tempDir . '/content/blog.php');
        $targetConn->pdo()->exec('DELETE FROM pages_index');
        $rebuilt = $migrator->rebuildProjection();
        self::assertSame(2, $rebuilt['templates']);
        self::assertSame(3, $rebuilt['pages']);
        self::assertSame([], $rebuilt['warnings']);
        self::assertFileExists($this->tempDir . '/content/blog.php/renamed-post/page.json');
        self::assertSame([['n' => 3]], $this->rows($targetConn->pdo(), 'SELECT COUNT(*) AS n FROM pages_index'));
    }

    public function testSourcesFromVersion22OnAreMigratedDirectly(): void
    {
        // Upstream changed only the schema after 2.2 - nothing an upgrade with upstream would add to the data.
        foreach (['2.2', '2.2.1', '2.3', '2.4'] as $n => $version) {
            [$targetConn, , , $migrator] = $this->makeTarget($this->tempDir . '/target' . $n . '.sqlite');
            $result = $migrator->migrateFromPdo($this->buildLegacySource($this->tempDir . '/source' . $n . '.sqlite', $version), force: true);

            self::assertSame(4, $result['pages'], 'source at version ' . $version);
            self::assertSame([['n' => 4]], $this->rows($targetConn->pdo(), 'SELECT COUNT(*) AS n FROM pages_index'));
        }
    }

    public function testMigrationRejectsOutdatedOrIncompleteSources(): void
    {
        [$targetConn, , , $migrator] = $this->makeTarget($this->tempDir . '/target.sqlite');

        foreach (['2.1', '2.2RC1', '2.2.beta', '1.4.7'] as $n => $version) {
            $old = $this->buildLegacySource($this->tempDir . '/old' . $n . '.sqlite', $version);
            try {
                $ignored = $migrator->migrateFromPdo($old);
                self::fail('A source older than 2.2 must be refused: ' . $ignored['pages']);
            } catch (RuntimeException $e) {
                self::assertStringContainsString('version ' . $version, $e->getMessage());
                self::assertStringContainsString('upstream CouchCMS 2.4', $e->getMessage());
            }
        }

        $duplicate = $this->buildLegacySource($this->tempDir . '/duplicate.sqlite', '2.2.1');
        $duplicate->exec("INSERT INTO couch_fields (id, template_id, name, label, k_type, search_type, k_order, deleted) VALUES (12, 1, 'price', 'Old price', 'text', 'text', 3, 1)");
        try {
            $ignored = $migrator->migrateFromPdo($duplicate);
            self::fail('Two fields of the same name in one template must be refused: ' . $ignored['pages']);
        } catch (RuntimeException $e) {
            self::assertStringContainsString('"price" (template id 1, 2 times)', $e->getMessage());
        }

        $unknown = $this->buildLegacySource($this->tempDir . '/unknown.sqlite', null);
        try {
            $ignored = $migrator->migrateFromPdo($unknown);
            self::fail('A source without a version must be refused: ' . $ignored['pages']);
        } catch (RuntimeException $e) {
            self::assertStringContainsString('k_couch_version', $e->getMessage());
        }

        $incomplete = $this->buildLegacySource($this->tempDir . '/incomplete.sqlite');
        $incomplete->exec('DROP TABLE couch_pages');
        try {
            $ignored = $migrator->migrateFromPdo($incomplete);
            self::fail('A source without couch_pages must be refused: ' . $ignored['pages']);
        } catch (RuntimeException $e) {
            self::assertStringContainsString('couch_pages', $e->getMessage());
        }

        // nothing was written by the refused runs
        self::assertSame([], $this->rows($targetConn->pdo(), "SELECT name FROM sqlite_master WHERE name = 'couch_users'"));
        self::assertSame([], array_values(array_diff(scandir($this->tempDir . '/content') ?: [], ['.', '..'])));
    }

    public function testBinCouchCliLifecycleCommandsWorkEndToEnd(): void
    {
        $cliDb = $this->tempDir . '/cli/db/cli.sqlite';
        $cliContent = $this->tempDir . '/content';
        $dumpFile = $this->tempDir . '/snapshot.json';
        $staticDir = $this->tempDir . '/out';
        $storage = ['--db=' . $cliDb, '--content=' . $cliContent];

        // --- install: password from the environment, never from argv
        $install = $this->runCli(['install', ...$storage], ['COUCH_ADMIN_PASSWORD' => 'Cli!Pass#2026']);
        self::assertSame(0, $install['code'], $install['out'] . $install['err']);
        self::assertStringContainsString('initialized cleanly', $install['out']);
        self::assertStringNotContainsString('Generated admin password', $install['out']);

        $pdo = new SqliteConnection($cliDb)->pdo();
        $admin = $this->rows($pdo, 'SELECT name, password, access_level FROM couch_users');
        self::assertCount(1, $admin);
        self::assertSame('admin', $admin[0]['name']);
        self::assertIsString($admin[0]['password']);
        self::assertTrue(password_verify('Cli!Pass#2026', $admin[0]['password']));

        // --- user:create
        $created = $this->runCli(['user:create', 'editor1', 'editor@example.test', ...$storage], ['COUCH_USER_PASSWORD' => 'Editor!Pass#2026']);
        self::assertSame(0, $created['code'], $created['out'] . $created['err']);
        self::assertStringContainsString('Created user editor1 (level 7)', $created['out']);

        $viaStdin = $this->runCli(['user:create', 'author1', 'author@example.test', '--level=2', ...$storage], [], "Stdin!Pass#2026\n");
        self::assertSame(0, $viaStdin['code'], $viaStdin['out'] . $viaStdin['err']);
        $author = $this->rows($pdo, "SELECT password, access_level FROM couch_users WHERE name = 'author1'");
        self::assertCount(1, $author);
        self::assertSame(2, $author[0]['access_level']);
        self::assertIsString($author[0]['password']);
        self::assertTrue(password_verify('Stdin!Pass#2026', $author[0]['password']));

        $dupName = $this->runCli(['user:create', 'editor1', 'other@example.test', ...$storage], ['COUCH_USER_PASSWORD' => 'x']);
        self::assertSame(1, $dupName['code']);
        self::assertStringContainsString('exists already', $dupName['out']);
        $dupMail = $this->runCli(['user:create', 'editor2', 'EDITOR@Example.Test', ...$storage], ['COUCH_USER_PASSWORD' => 'x']);
        self::assertSame(1, $dupMail['code']);
        self::assertStringContainsString('already used', $dupMail['out']);
        $badLevel = $this->runCli(['user:create', 'editor3', 'e3@example.test', '--level=5', ...$storage], ['COUCH_USER_PASSWORD' => 'x']);
        self::assertSame(1, $badLevel['code']);
        self::assertStringContainsString('Invalid access level "5"', $badLevel['out']);
        $noPassword = $this->runCli(['user:create', 'editor4', 'e4@example.test', ...$storage]);
        self::assertSame(1, $noPassword['code']);
        self::assertStringContainsString('No password given', $noPassword['out']);
        self::assertSame([['n' => 3]], $this->rows($pdo, 'SELECT COUNT(*) AS n FROM couch_users'));

        // --- content written behind the back of the page-save hooks, then content:rebuild
        $this->seedSite($pdo);
        $refused = $this->runCli(['content:rebuild', ...$storage]);
        self::assertSame(1, $refused['code']);
        self::assertStringContainsString('without --force', $refused['err']);
        self::assertFileDoesNotExist($cliContent . '/blog.php/hello-world/page.json');

        $rebuilt = $this->runCli(['content:rebuild', '--force', ...$storage]);
        self::assertSame(0, $rebuilt['code'], $rebuilt['out'] . $rebuilt['err']);
        self::assertStringContainsString('3 templates, 6 pages', $rebuilt['out']);
        self::assertFileExists($cliContent . '/blog.php/hello-world/page.json');
        self::assertFileExists($cliContent . '/members.php/secret/page.json');

        // --- dump round trip restores equal rows and regenerates content/
        $export = $this->runCli(['dump:export', $dumpFile, ...$storage]);
        self::assertSame(0, $export['code'], $export['out'] . $export['err']);
        self::assertFileExists($dumpFile);
        self::assertSame(0o600, fileperms($dumpFile) & 0o777);
        $before = $this->snapshotLegacyTables($pdo);
        self::assertCount(3, $before['couch_users']);
        self::assertCount(6, $before['couch_pages']);
        self::assertCount(6, $before['couch_data_text']);

        $pdo->exec('DELETE FROM couch_pages WHERE id = 100');
        $pdo->exec('DELETE FROM couch_data_text WHERE page_id = 100');
        $pdo->exec("UPDATE couch_users SET email = 'changed@example.test' WHERE name = 'editor1'");
        $pdo->exec("INSERT INTO couch_users (name, title, password, email, access_level) VALUES ('intruder', 'Intruder', 'x', 'intruder@example.test', 10)");
        $pdo->exec("INSERT INTO couch_pages (id, template_id, page_title, page_name, publish_date, status) VALUES (999, 1, 'Later', 'added-later', '2020-01-01 00:00:00', 1)");
        self::assertNotEquals($before, $this->snapshotLegacyTables($pdo));

        $importRefused = $this->runCli(['dump:import', $dumpFile, ...$storage]);
        self::assertSame(1, $importRefused['code']);
        self::assertStringContainsString('without --force', $importRefused['err']);
        self::assertNotEquals($before, $this->snapshotLegacyTables($pdo));

        $import = $this->runCli(['dump:import', $dumpFile, '--force', ...$storage]);
        self::assertSame(0, $import['code'], $import['out'] . $import['err']);
        self::assertStringContainsString('Snapshot restored', $import['out']);
        self::assertStringContainsString('3 templates, 6 pages', $import['out']);
        self::assertSame($before, $this->snapshotLegacyTables($pdo));
        self::assertFileExists($cliContent . '/blog.php/hello-world/page.json');
        self::assertDirectoryDoesNotExist($cliContent . '/blog.php/added-later');
        self::assertSame([['n' => 6]], $this->rows($pdo, 'SELECT COUNT(*) AS n FROM pages_index'));

        // --- index:sync / index:rebuild
        $sync = $this->runCli(['index:sync', ...$storage]);
        self::assertSame(0, $sync['code'], $sync['out'] . $sync['err']);
        self::assertStringContainsString('Sync complete: 0 indexed, 6 unchanged, 0 deleted', $sync['out']);

        $rebuildRefused = $this->runCli(['index:rebuild', ...$storage]);
        self::assertSame(1, $rebuildRefused['code']);
        self::assertSame([['n' => 6]], $this->rows($pdo, 'SELECT COUNT(*) AS n FROM pages_index'));
        $indexRebuilt = $this->runCli(['index:rebuild', '-f', ...$storage]);
        self::assertSame(0, $indexRebuilt['code'], $indexRebuilt['out'] . $indexRebuilt['err']);
        self::assertStringContainsString('6 pages indexed', $indexRebuilt['out']);

        // --- export:static: only what an anonymous visitor may see, plain text escaped
        $static = $this->runCli(['export:static', $staticDir, ...$storage]);
        self::assertSame(0, $static['code'], $static['out'] . $static['err']);
        self::assertStringContainsString('Exported 1 static pages', $static['out']);

        $html = (string) file_get_contents($staticDir . '/blog.php/hello-world.html');
        self::assertStringContainsString('<title>Hello &lt;World&gt;</title>', $html);
        self::assertStringContainsString('<section data-field="summary">&lt;b&gt;plain&lt;/b&gt; &amp; text</section>', $html);
        self::assertStringContainsString('<section data-field="body"><p>Rich <em>body</em></p></section>', $html);
        self::assertFileDoesNotExist($staticDir . '/blog.php/from-the-future.html');
        self::assertFileDoesNotExist($staticDir . '/blog.php/unpublished.html');
        self::assertFileDoesNotExist($staticDir . '/blog.php/members-only.html');
        self::assertDirectoryDoesNotExist($staticDir . '/members.php');
        self::assertDirectoryDoesNotExist($staticDir . '/tile.php');
        self::assertStringNotContainsString('TOP SECRET', $this->concatFiles($staticDir));
        $searchIndex = json_decode((string) file_get_contents($staticDir . '/search-index.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(
            [['template' => 'blog.php', 'slug' => 'hello-world', 'title' => 'Hello <World>', 'url' => '/blog.php/hello-world.html']],
            $searchIndex,
        );

        // a page that becomes protected disappears from the bundle on the next export
        $pdo->exec('UPDATE couch_templates SET access_level = 2 WHERE id = 1');
        self::assertSame(0, $this->runCli(['content:rebuild', '--force', ...$storage])['code']);
        $again = $this->runCli(['export:static', $staticDir, ...$storage]);
        self::assertSame(0, $again['code'], $again['out'] . $again['err']);
        self::assertStringContainsString('Exported 0 static pages', $again['out']);
        self::assertFileDoesNotExist($staticDir . '/blog.php/hello-world.html');

        // --- one unreadable file is reported, the rest is still processed, the exit status says so
        $pdo->exec('UPDATE couch_templates SET access_level = 0 WHERE id = 1');
        self::assertSame(0, $this->runCli(['content:rebuild', '--force', ...$storage])['code']);
        file_put_contents($cliContent . '/blog.php/members-only/page.json', '{ broken');
        $broken = $this->runCli(['index:sync', ...$storage]);
        self::assertSame(1, $broken['code']);
        self::assertStringContainsString('blog.php/members-only/page.json', $broken['err']);
        self::assertStringContainsString('Sync complete: 0 indexed, 5 unchanged, 0 deleted', $broken['out']);
        $brokenExport = $this->runCli(['export:static', $staticDir, ...$storage]);
        self::assertSame(1, $brokenExport['code']);
        self::assertStringContainsString('Exported 1 static pages', $brokenExport['out']);
        self::assertFileExists($staticDir . '/blog.php/hello-world.html');
    }

    public function testBinCouchReadsDatabaseContentDirAndPrefixFromConfig(): void
    {
        $siteDir = $this->tempDir . '/site';
        mkdir($siteDir, 0o750, true);
        $configFile = $siteDir . '/config.php';
        file_put_contents($configFile, <<<'PHP'
            <?php
                if ( !defined('K_COUCH_DIR') ) die(); // cannot be loaded directly
                define( 'K_GMT_OFFSET', +5.5 );
                define( 'K_SQLITE_PATH', __DIR__ . '/data/site.sqlite' );
                define( 'K_CONTENT_DIR', __DIR__ . '/pages/' );
                define( 'K_DB_TABLES_PREFIX', 'cfg_' );
            PHP);
        $env = ['COUCH_CONFIG' => $configFile];

        $install = $this->runCli(['install', '--admin-user=siteadmin'], $env + ['COUCH_ADMIN_PASSWORD' => 'Cfg!Pass#2026']);
        self::assertSame(0, $install['code'], $install['out'] . $install['err']);
        self::assertStringContainsString($siteDir . '/data/site.sqlite', $install['out']);
        self::assertFileExists($siteDir . '/data/site.sqlite');
        self::assertDirectoryExists($siteDir . '/pages');

        $pdo = new SqliteConnection($siteDir . '/data/site.sqlite')->pdo();
        self::assertSame([['name' => 'siteadmin', 'access_level' => 10]], $this->rows($pdo, 'SELECT name, access_level FROM cfg_couch_users'));
        self::assertSame([['n' => 1]], $this->rows($pdo, "SELECT COUNT(*) AS n FROM cfg_couch_settings WHERE k_key = 'k_couch_version'"));
        self::assertSame([], $this->rows($pdo, "SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'couch_users'"));

        $user = $this->runCli(['user:create', 'cfguser', 'cfg@example.test'], $env, "Cfg!User#2026\n");
        self::assertSame(0, $user['code'], $user['out'] . $user['err']);
        self::assertSame([['n' => 2]], $this->rows($pdo, 'SELECT COUNT(*) AS n FROM cfg_couch_users'));

        // command line options win over the configuration
        $other = $this->runCli(['install', '--prefix=alt_', '--db=' . $siteDir . '/data/alt.sqlite'], $env + ['COUCH_ADMIN_PASSWORD' => 'Alt!Pass#2026']);
        self::assertSame(0, $other['code'], $other['out'] . $other['err']);
        $altPdo = new SqliteConnection($siteDir . '/data/alt.sqlite')->pdo();
        self::assertSame([['n' => 1]], $this->rows($altPdo, 'SELECT COUNT(*) AS n FROM alt_couch_users'));

        $bad = $this->runCli(['install', '--prefix=x; DROP TABLE y'], $env);
        self::assertNotSame(0, $bad['code']);
    }

    public function testBinCouchMigrateCommandReportsWarningsAndProtectsExistingData(): void
    {
        $source = $this->buildLegacySource($this->tempDir . '/source.sqlite');
        unset($source);
        $storage = ['--db=' . $this->tempDir . '/migrated/couch.sqlite', '--content=' . $this->tempDir . '/content'];
        $dsn = '--dsn=sqlite:' . $this->tempDir . '/source.sqlite';

        $first = $this->runCli(['migrate:mysql-to-flatfile', $dsn, ...$storage]);
        self::assertSame(0, $first['code'], $first['out'] . $first['err']);
        self::assertStringContainsString('Migration complete: 3 templates, 4 pages, 2 users, 1 comments, 1 relations.', $first['out']);
        self::assertStringContainsString('couch_sub_templates', $first['err']);
        self::assertStringContainsString('website', $first['err']);
        self::assertFileExists($this->tempDir . '/content/blog.php/migrated-post/page.json');

        $second = $this->runCli(['migrate:mysql-to-flatfile', $dsn, ...$storage]);
        self::assertSame(1, $second['code']);
        self::assertStringContainsString('without --force', $second['err']);

        $forced = $this->runCli(['migrate:mysql-to-flatfile', $dsn, '--force', ...$storage]);
        self::assertSame(0, $forced['code'], $forced['out'] . $forced['err']);

        $old = $this->buildLegacySource($this->tempDir . '/old.sqlite', '2.1');
        unset($old);
        $refused = $this->runCli(['migrate:mysql-to-flatfile', '--dsn=sqlite:' . $this->tempDir . '/old.sqlite', '--force', ...$storage]);
        self::assertSame(1, $refused['code']);
        self::assertStringContainsString('upstream CouchCMS 2.4', $refused['out']);
    }

    /**
     * Runs bin/couch in a separate process. The site configuration is ignored unless COUCH_CONFIG is given.
     *
     * @param list<string> $args
     * @param array<string, string> $env
     * @return array{code: int, out: string, err: string}
     */
    private function runCli(array $args, array $env = [], ?string $stdin = null): array
    {
        $cli = dirname(__DIR__, 2) . '/bin/couch';
        $cmd = array_values(array_merge([PHP_BINARY, $cli], $args, ['--no-ansi']));
        $inherited = getenv();
        unset($inherited['COUCH_USER_PASSWORD'], $inherited['COUCH_ADMIN_PASSWORD'], $inherited['COUCH_MYSQL_PASSWORD']);
        $fullEnv = $env + ['COUCH_CONFIG' => '', 'COLUMNS' => '500'] + $inherited;

        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $fullEnv);
        self::assertIsResource($proc);
        if ($stdin !== null) {
            fwrite($pipes[0], $stdin);
        }
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return ['code' => proc_close($proc), 'out' => $stdout, 'err' => $stderr];
    }

    /**
     * A source database the way an upstream (MySQL era) 2.4 site looks like, reduced to what matters:
     * its own DDL (not installLegacySchema()), no couch_attachments / couch_sub_templates tables and an
     * extra column the target does not know.
     */
    private function buildLegacySource(string $path, ?string $version = '2.4'): PDO
    {
        $pdo = new PDO('sqlite:' . $path);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        foreach ([
            'CREATE TABLE couch_templates (id INTEGER PRIMARY KEY, name TEXT NOT NULL, description TEXT, clonable INT DEFAULT 0, executable INT DEFAULT 1, title TEXT, access_level INT DEFAULT 0, commentable INT DEFAULT 0, hidden INT DEFAULT 0, k_order INT DEFAULT 0, dynamic_folders INT DEFAULT 0, nested_pages INT DEFAULT 0, gallery INT DEFAULT 0, deleted INT DEFAULT 0)',
            'CREATE TABLE couch_fields (id INTEGER PRIMARY KEY, template_id INT NOT NULL, name TEXT NOT NULL, label TEXT, k_type TEXT NOT NULL, search_type TEXT, k_order INT DEFAULT 0, required INT DEFAULT 0, deleted INT DEFAULT 0)',
            'CREATE TABLE couch_folders (id INTEGER PRIMARY KEY, pid INT DEFAULT -1, template_id INT NOT NULL, name TEXT NOT NULL, title TEXT, access_level INT DEFAULT 0, weight INT DEFAULT 0)',
            'CREATE TABLE couch_pages (id INTEGER PRIMARY KEY, template_id INT NOT NULL, parent_id INT DEFAULT 0, page_title TEXT, page_name TEXT, creation_date TEXT, modification_date TEXT, publish_date TEXT, status INT, is_master INT DEFAULT 0, page_folder_id INT DEFAULT -1, access_level INT DEFAULT 0, comments_count INT DEFAULT 0, comments_open INT DEFAULT 1)',
            'CREATE TABLE couch_data_text (page_id INT NOT NULL, field_id INT NOT NULL, value TEXT, search_value TEXT, PRIMARY KEY (page_id, field_id))',
            'CREATE TABLE couch_data_numeric (page_id INT NOT NULL, field_id INT NOT NULL, value REAL, PRIMARY KEY (page_id, field_id))',
            'CREATE TABLE couch_fulltext (page_id INTEGER PRIMARY KEY, title TEXT, content TEXT)',
            'CREATE TABLE couch_users (id INTEGER PRIMARY KEY, name TEXT NOT NULL, title TEXT, password TEXT NOT NULL, email TEXT NOT NULL, activation_key TEXT, registration_date TEXT, access_level INT DEFAULT 0, disabled INT DEFAULT 0, system INT DEFAULT 0, website TEXT)',
            'CREATE TABLE couch_levels (id INTEGER PRIMARY KEY, name TEXT NOT NULL, title TEXT, k_level INT DEFAULT 0, disabled INT DEFAULT 0)',
            'CREATE TABLE couch_settings (k_key TEXT PRIMARY KEY, k_value TEXT)',
            'CREATE TABLE couch_comments (id INTEGER PRIMARY KEY, tpl_id INT NOT NULL, page_id INT NOT NULL, user_id INT, name TEXT, email TEXT, link TEXT, ip_addr TEXT, date TEXT, data TEXT, approved INT DEFAULT 0)',
            'CREATE TABLE couch_relations (pid INT NOT NULL, fid INT NOT NULL, cid INT NOT NULL, weight INT DEFAULT 0, PRIMARY KEY (pid, fid, cid))',

            "INSERT INTO couch_templates (id, name, title, clonable, commentable, hidden, access_level) VALUES (1, 'blog.php', 'Blog', 1, 1, 0, 0)",
            "INSERT INTO couch_templates (id, name, title, clonable, commentable, hidden, access_level) VALUES (2, 'members/area.php', 'Members', 1, 0, 0, 7)",
            "INSERT INTO couch_templates (id, name, title, clonable, commentable, hidden, access_level) VALUES (3, 'tile.php', 'Tile', 1, 0, 1, 0)",
            "INSERT INTO couch_templates (id, name, title, clonable, deleted) VALUES (4, 'gone.php', 'Deleted template', 1, 1)",
            "INSERT INTO couch_fields (id, template_id, name, label, k_type, search_type, k_order) VALUES (10, 1, 'article_body', 'Body', 'richtext', 'text', 1)",
            "INSERT INTO couch_fields (id, template_id, name, label, k_type, search_type, k_order) VALUES (11, 1, 'price', 'Price', 'text', 'decimal', 2)",
            "INSERT INTO couch_fields (id, template_id, name, label, k_type, search_type, k_order) VALUES (20, 2, 'memo', 'Memo', 'text', 'text', 1)",
            "INSERT INTO couch_folders (id, pid, template_id, name, title, access_level) VALUES (5, -1, 1, 'news', 'News', 0)",
            "INSERT INTO couch_folders (id, pid, template_id, name, title, access_level) VALUES (6, -1, 1, 'internal', 'Internal', 4)",
            "INSERT INTO couch_pages (id, template_id, parent_id, page_title, page_name, publish_date, status, page_folder_id, access_level) VALUES (100, 1, 0, 'Migrated Post', 'migrated-post', '2026-12-01 09:00:00', 1, 5, 0)",
            "INSERT INTO couch_pages (id, template_id, parent_id, page_title, page_name, publish_date, status, page_folder_id, access_level) VALUES (101, 1, 0, 'Internal Post', 'internal-post', '2026-12-01 10:00:00', 1, 6, 0)",
            "INSERT INTO couch_pages (id, template_id, parent_id, page_title, page_name, publish_date, status, page_folder_id, access_level) VALUES (102, 1, 100, 'Migrated Post (draft)', 'draft-of-migrated-post', '0000-00-00 00:00:00', 0, 5, 0)",
            "INSERT INTO couch_pages (id, template_id, parent_id, page_title, page_name, publish_date, status, page_folder_id, access_level) VALUES (200, 2, 0, 'Secret', 'secret', '2026-12-01 11:00:00', 1, -1, 0)",
            "INSERT INTO couch_pages (id, template_id, parent_id, page_title, page_name, publish_date, status, page_folder_id, access_level) VALUES (300, 3, 0, 'Tile', 'tile-1', '2026-12-01 12:00:00', 1, -1, 0)",
            "INSERT INTO couch_data_text (page_id, field_id, value, search_value) VALUES (100, 10, '<p>Legacy <strong>HTML</strong> migrated cleanly.</p>', 'Legacy HTML migrated cleanly.')",
            "INSERT INTO couch_data_text (page_id, field_id, value, search_value) VALUES (101, 10, '<p>Internal only.</p>', 'Internal only.')",
            "INSERT INTO couch_data_text (page_id, field_id, value, search_value) VALUES (200, 20, 'confidential memo', 'confidential memo')",
            'INSERT INTO couch_data_numeric (page_id, field_id, value) VALUES (100, 11, 19.5)',
            "INSERT INTO couch_users (id, name, title, password, email, access_level, system, website) VALUES (7, 'root', 'Root', '\$2y\$10\$legacyhashlegacyhashlegacyhashlegacyhashlegacyhashle', 'root@example.test', 10, 1, 'https://example.test')",
            "INSERT INTO couch_users (id, name, title, password, email, access_level, system, website) VALUES (9, 'editor', 'Editor', 'p\$BlegacyPortableHash', 'editor@example.test', 7, 0, NULL)",
            "INSERT INTO couch_levels (id, name, title, k_level) VALUES (1, 'superadmin', 'Super Admin', 10), (2, 'admin', 'Administrator', 7), (3, 'authenticated_user_special', 'Authenticated User (Special)', 4), (4, 'authenitcated_user', 'Authenticated User', 2), (5, 'unauthenticated_user', 'Everybody', 0)",
            "INSERT INTO couch_settings (k_key, k_value) VALUES ('secret_key', 'abc')",
            "INSERT INTO couch_comments (id, tpl_id, page_id, user_id, name, email, date, data, approved) VALUES (40, 1, 100, 0, 'Visitor', 'v@example.test', '2026-12-02 08:00:00', 'Nice post', 1)",
            'INSERT INTO couch_relations (pid, fid, cid, weight) VALUES (100, 10, 101, 0)',
        ] as $sql) {
            $pdo->exec($sql);
        }

        if ($version !== null) {
            $stmt = $pdo->prepare("INSERT INTO couch_settings (k_key, k_value) VALUES ('k_couch_version', :v)");
            $stmt->execute([':v' => $version]);
        }

        return $pdo;
    }

    /**
     * @return array{SqliteConnection, ContentFileStore, SqliteIndexRepository, MysqlToHybridMigrator}
     */
    private function makeTarget(string $path): array
    {
        $conn = new SqliteConnection($path);
        $fileStore = new ContentFileStore($this->tempDir . '/content');
        $indexRepo = new SqliteIndexRepository($conn);
        $migrator = new MysqlToHybridMigrator(
            new LegacyDatabaseBridge($path, $conn),
            new ContentSyncService($fileStore, $indexRepo),
        );

        return [$conn, $fileStore, $indexRepo, $migrator];
    }

    /**
     * A small site written straight into the couch_* tables, the way code paths that bypass the page-save
     * hooks do it: a public template, a protected one and a hidden one.
     */
    private function seedSite(PDO $pdo): void
    {
        foreach ([
            "INSERT INTO couch_templates (id, name, title, clonable, executable, access_level, hidden) VALUES (1, 'blog.php', 'Blog', 1, 1, 0, 0)",
            "INSERT INTO couch_templates (id, name, title, clonable, executable, access_level, hidden) VALUES (2, 'members.php', 'Members', 1, 1, 7, 0)",
            "INSERT INTO couch_templates (id, name, title, clonable, executable, access_level, hidden) VALUES (3, 'tile.php', 'Tile', 1, 1, 0, 1)",
            "INSERT INTO couch_fields (id, template_id, name, label, k_type, search_type, k_order) VALUES (10, 1, 'summary', 'Summary', 'text', 'text', 1)",
            "INSERT INTO couch_fields (id, template_id, name, label, k_type, search_type, k_order) VALUES (11, 1, 'body', 'Body', 'richtext', 'text', 2)",
            "INSERT INTO couch_fields (id, template_id, name, label, k_type, search_type, k_order) VALUES (20, 2, 'memo', 'Memo', 'text', 'text', 1)",
            "INSERT INTO couch_fields (id, template_id, name, label, k_type, search_type, k_order) VALUES (30, 3, 'tile_text', 'Text', 'text', 'text', 1)",
            "INSERT INTO couch_pages (id, template_id, page_title, page_name, publish_date, status, access_level) VALUES (100, 1, 'Hello <World>', 'hello-world', '2020-01-01 09:00:00', 1, 0)",
            "INSERT INTO couch_pages (id, template_id, page_title, page_name, publish_date, status, access_level) VALUES (101, 1, 'Future', 'from-the-future', '2999-01-01 00:00:00', 1, 0)",
            "INSERT INTO couch_pages (id, template_id, page_title, page_name, publish_date, status, access_level) VALUES (102, 1, 'Unpublished', 'unpublished', '0000-00-00 00:00:00', 0, 0)",
            "INSERT INTO couch_pages (id, template_id, page_title, page_name, publish_date, status, access_level) VALUES (103, 1, 'Members only', 'members-only', '2020-01-02 09:00:00', 1, 2)",
            "INSERT INTO couch_pages (id, template_id, page_title, page_name, publish_date, status, access_level) VALUES (200, 2, 'Secret', 'secret', '2020-01-03 09:00:00', 1, 0)",
            "INSERT INTO couch_pages (id, template_id, page_title, page_name, publish_date, status, access_level) VALUES (300, 3, 'Tile', 'tile-1', '2020-01-04 09:00:00', 1, 0)",
            "INSERT INTO couch_data_text (page_id, field_id, value, search_value) VALUES (100, 10, '<b>plain</b> & text', 'plain & text')",
            "INSERT INTO couch_data_text (page_id, field_id, value, search_value) VALUES (100, 11, '<p>Rich <em>body</em></p>', 'Rich body')",
            "INSERT INTO couch_data_text (page_id, field_id, value, search_value) VALUES (101, 10, 'not yet', 'not yet')",
            "INSERT INTO couch_data_text (page_id, field_id, value, search_value) VALUES (103, 10, 'for members', 'for members')",
            "INSERT INTO couch_data_text (page_id, field_id, value, search_value) VALUES (200, 20, 'TOP SECRET', 'TOP SECRET')",
            "INSERT INTO couch_data_text (page_id, field_id, value, search_value) VALUES (300, 30, 'tile text', 'tile text')",
        ] as $sql) {
            $pdo->exec($sql);
        }
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function snapshotLegacyTables(PDO $pdo): array
    {
        $snapshot = [];
        foreach (MysqlToHybridMigrator::legacyTables() as $table) {
            $snapshot[$table] = $this->rows($pdo, 'SELECT * FROM ' . $table . ' ORDER BY 1, 2');
        }

        return $snapshot;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(PDO $pdo, string $sql): array
    {
        $stmt = $pdo->query($sql);
        self::assertNotFalse($stmt);
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            self::assertIsArray($row);
            $normalized = [];
            foreach ($row as $column => $value) {
                $normalized[(string) $column] = $value;
            }
            $rows[] = $normalized;
        }

        return $rows;
    }

    private function concatFiles(string $dir): string
    {
        $all = '';
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            $all .= is_dir($path) ? $this->concatFiles($path) : (string) file_get_contents($path);
        }

        return $all;
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir);
        if ($items === false) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($path) && !is_link($path)) {
                $this->removeDirectory($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
