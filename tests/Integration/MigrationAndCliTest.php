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
        // Build source PDO simulating legacy CouchCMS database tables
        $srcPdo = new PDO('sqlite:' . $this->tempDir . '/source.sqlite');
        $srcPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $srcBridge = new LegacyDatabaseBridge($this->tempDir . '/source.sqlite', new SqliteConnection($this->tempDir . '/source.sqlite'));
        $srcBridge->installLegacySchema();

        $srcPdo->exec("INSERT INTO couch_templates (id, name, title, clonable, executable, access_level, deleted) VALUES (1, 'blog.php', 'Blog', 1, 1, 0, 0)");
        $srcPdo->exec("INSERT INTO couch_fields (id, template_id, name, label, k_type, search_type, k_order, deleted) VALUES (10, 1, 'article_body', 'Body', 'richtext', 'text', 1, 0)");
        $srcPdo->exec("INSERT INTO couch_pages (id, template_id, page_title, page_name, publish_date, status, access_level) VALUES (100, 1, 'Migrated Post', 'migrated-post', '2026-12-01 09:00:00', 1, 0)");
        $srcPdo->exec("INSERT INTO couch_data_text (page_id, field_id, value, search_value) VALUES (100, 10, '<p>Legacy <strong>HTML</strong> migrated cleanly.</p>', 'Legacy HTML migrated cleanly.')");
        $srcPdo->exec("INSERT INTO couch_users (id, name, title, password, email, access_level) VALUES (1, 'root', 'Root', 'legacyhash', 'root@example.test', 10)");

        $targetPath = $this->tempDir . '/target.sqlite';
        $targetConn = new SqliteConnection($targetPath);
        $targetBridge = new LegacyDatabaseBridge($targetPath, $targetConn);
        $fileStore = new ContentFileStore($this->tempDir . '/content');
        $indexRepo = new SqliteIndexRepository($targetConn);
        $sync = new ContentSyncService($fileStore, $indexRepo);

        $migrator = new MysqlToHybridMigrator($targetBridge, $sync);
        $stats = $migrator->migrateFromPdo($srcPdo);

        self::assertSame(1, $stats['templates']);
        self::assertSame(1, $stats['pages']);
        self::assertSame(1, $stats['users']);

        self::assertFileExists($this->tempDir . '/content/blog.php/_schema.json');
        self::assertFileExists($this->tempDir . '/content/blog.php/migrated-post/page.json');
        self::assertFileExists($this->tempDir . '/content/blog.php/migrated-post/fields/article_body.html');

        $hits = $indexRepo->searchPages('migrated cleanly', 'blog.php', AccessLevel::Anonymous->value);
        self::assertCount(1, $hits);
        self::assertSame('migrated-post', $hits[0]['slug']);
    }

    public function testBinCouchCliLifecycleCommandsWorkEndToEnd(): void
    {
        $cli = dirname(__DIR__, 2) . '/bin/couch';
        $cliDb = $this->tempDir . '/cli.sqlite';
        $cliContent = $this->tempDir . '/content';
        $dumpFile = $this->tempDir . '/snapshot.json';
        $staticDir = $this->tempDir . '/out';

        /** @param list<string> $args */
        $runCli = static function (array $args) use ($cli): string {
            $cmd = array_values(array_merge([PHP_BINARY, $cli], $args));
            $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            self::assertIsResource($proc);
            $stdout = (string) stream_get_contents($pipes[1]);
            $stderr = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $code = proc_close($proc);
            self::assertSame(0, $code, 'CLI failed: ' . $stdout . "\n" . $stderr);

            return $stdout;
        };

        $outInstall = $runCli(['install', '--admin-password=Cli!Pass#2026', '--db=' . $cliDb, '--content=' . $cliContent]);
        self::assertStringContainsString('initialized cleanly', $outInstall);

        $outUser = $runCli(['user:create', 'editor1', 'editor@example.test', 'Editor!Pass#2026', '--db=' . $cliDb, '--content=' . $cliContent]);
        self::assertStringContainsString('Created user editor1', $outUser);

        $outDump = $runCli(['dump:export', $dumpFile, '--db=' . $cliDb, '--content=' . $cliContent]);
        self::assertStringContainsString('Snapshot exported', $outDump);
        self::assertFileExists($dumpFile);

        $outImport = $runCli(['dump:import', $dumpFile, '--db=' . $cliDb, '--content=' . $cliContent]);
        self::assertStringContainsString('Snapshot restored', $outImport);

        $outSync = $runCli(['index:sync', '--db=' . $cliDb, '--content=' . $cliContent]);
        self::assertStringContainsString('Sync complete', $outSync);

        $outStatic = $runCli(['export:static', $staticDir, '--db=' . $cliDb, '--content=' . $cliContent]);
        self::assertStringContainsString('Exported', $outStatic);
        self::assertFileExists($staticDir . '/search-index.json');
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
