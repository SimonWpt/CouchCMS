<?php

declare(strict_types=1);

namespace CouchCMS\Tests\Integration;

use CouchCMS\Domain\AccessLevel;
use CouchCMS\Domain\FieldDefinition;
use CouchCMS\Domain\FieldType;
use CouchCMS\Domain\PageRecord;
use CouchCMS\Domain\PageStatus;
use CouchCMS\Domain\TemplateSchema;
use CouchCMS\Security\PasswordHasher;
use CouchCMS\Storage\Filesystem\ContentFileStore;
use CouchCMS\Storage\Filesystem\ContentSyncService;
use CouchCMS\Storage\Filesystem\LegacyPageSyncBridge;
use CouchCMS\Storage\Sqlite\LegacyDatabaseBridge;
use CouchCMS\Storage\Sqlite\SqliteConnection;
use CouchCMS\Storage\Sqlite\SqliteIndexRepository;
use CouchCMS\Storage\Sqlite\SqliteRuntimeRepositories;
use CouchCMS\Storage\Sqlite\SqliteSchema;
use PHPUnit\Framework\TestCase;

final class HybridStorageTest extends TestCase
{
    private string $tempDir;

    private string $sqlitePath;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/couchcms_hybrid_' . bin2hex(random_bytes(4));
        mkdir($this->tempDir . '/content', 0o750, true);
        mkdir($this->tempDir . '/db', 0o750, true);
        $this->sqlitePath = $this->tempDir . '/db/couch.sqlite';
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);
    }

    public function testHybridStoreExtractsFieldsEnforcesAccessControlAndSyncsExternalEdits(): void
    {
        $conn = new SqliteConnection($this->sqlitePath);
        new SqliteSchema($conn)->migrate();

        $fileStore = new ContentFileStore($this->tempDir . '/content');
        $indexRepo = new SqliteIndexRepository($conn);
        $sync = new ContentSyncService($fileStore, $indexRepo);

        $schema = new TemplateSchema(
            name: 'articles',
            title: 'Articles',
            clonable: true,
            fields: [
                new FieldDefinition('summary', FieldType::Text),
                new FieldDefinition('body', FieldType::Richtext),
                new FieldDefinition('price', FieldType::Text, searchType: 'decimal'),
            ],
        );
        $sync->saveSchema($schema);

        $publicPage = new PageRecord(
            id: 1,
            templateName: 'articles',
            slug: 'hybrid-sqlite-guide',
            title: 'Hybrid SQLite Architecture Guide',
            status: PageStatus::Published,
            accessLevel: AccessLevel::Anonymous,
            publishDate: '2026-12-01 10:00:00',
            fields: [
                'summary' => 'SQLite FTS5 plus readable files',
                'body' => '<p>CouchCMS now indexes <strong>clean HTML</strong> in SQLite.</p>',
                'price' => '49.50',
            ],
        );

        $secretPage = new PageRecord(
            id: 2,
            templateName: 'articles',
            slug: 'admin-roadmap',
            title: 'Confidential Internal Roadmap',
            status: PageStatus::Published,
            accessLevel: AccessLevel::Admin,
            publishDate: '2026-12-02 10:00:00',
            fields: [
                'summary' => 'Confidential admin pricing',
                'body' => '<p>Secret SQLite roadmap detail.</p>',
                'price' => '999.00',
            ],
        );

        $sync->savePage($publicPage, $schema);
        $sync->savePage($secretPage, $schema);

        self::assertFileExists($this->tempDir . '/content/articles/_schema.json');
        self::assertFileExists($this->tempDir . '/content/articles/hybrid-sqlite-guide/page.json');
        self::assertFileExists($this->tempDir . '/content/articles/hybrid-sqlite-guide/fields/body.html');

        $reloaded = $fileStore->loadPage('articles', 'hybrid-sqlite-guide');
        self::assertNotNull($reloaded);
        self::assertSame('<p>CouchCMS now indexes <strong>clean HTML</strong> in SQLite.</p>', $reloaded->fields['body']);

        // Access control MUST isolate admin pages in query, FTS5 search, and aggregates
        $anonQuery = $indexRepo->queryPages('articles', AccessLevel::Anonymous->value);
        self::assertSame(1, $anonQuery['total']);
        self::assertSame('hybrid-sqlite-guide', $anonQuery['rows'][0]['slug']);

        $adminQuery = $indexRepo->queryPages('articles', AccessLevel::Admin->value);
        self::assertSame(2, $adminQuery['total']);

        $anonSearch = $indexRepo->searchPages('roadmap SQLite', 'articles', AccessLevel::Anonymous->value);
        self::assertCount(0, $anonSearch);

        $sqliteSearch = $indexRepo->searchPages('SQLite', 'articles', AccessLevel::Anonymous->value);
        self::assertCount(1, $sqliteSearch);
        self::assertSame('hybrid-sqlite-guide', $sqliteSearch[0]['slug']);

        self::assertSame(49.50, $indexRepo->aggregate('sum', 'articles', 'price', AccessLevel::Anonymous->value));
        self::assertSame(1048.50, $indexRepo->aggregate('sum', 'articles', 'price', AccessLevel::Admin->value));

        // Simulate external Git/editor modification on extracted HTML field
        file_put_contents(
            $this->tempDir . '/content/articles/hybrid-sqlite-guide/fields/body.html',
            '<p>Updated offline with keyword quantumcache.</p>',
        );
        $stats = $sync->syncAll();
        self::assertSame(1, $stats['indexed']);
        self::assertSame(1, $stats['unchanged']);

        $offlineHit = $indexRepo->searchPages('quantumcache', null, AccessLevel::Anonymous->value);
        self::assertCount(1, $offlineHit);
        self::assertSame('hybrid-sqlite-guide', $offlineHit[0]['slug']);
    }

    public function testRuntimeRepositoriesAndConcurrentWalTransactions(): void
    {
        $conn = new SqliteConnection($this->sqlitePath);
        new SqliteSchema($conn)->migrate();
        $repos = new SqliteRuntimeRepositories($conn);

        $hasher = new PasswordHasher();
        $uid = $repos->createUser(
            'admin',
            'Administrator',
            'admin@example.test',
            $hasher->hash('Admin!2026#Pass'),
            AccessLevel::SuperAdmin,
            false,
            true,
        );

        $token = bin2hex(random_bytes(32));
        $repos->issueSession($uid, $token, 3600, '127.0.0.1', 'PHPUnit');
        $verified = $repos->verifySessionUser($token);
        self::assertNotNull($verified);
        self::assertSame('admin', $verified->name);

        $repos->revokeAllUserSessions($uid);
        self::assertNull($repos->verifySessionUser($token));

        // Global cross-page comment throttle window
        self::assertTrue($repos->acquireActionWindow('203.0.113.5', 'comment', 15));
        self::assertFalse($repos->acquireActionWindow('203.0.113.5', 'comment', 15));

        $repos->setRelations(1, 'related_posts', [5, 8, 13]);
        self::assertSame([5, 8, 13], $repos->getRelatedChildIds(1, 'related_posts'));

        // Atomic WAL increment across two separate processes simulating concurrent writes
        $repos->setSetting('concurrent_counter', '0');
        $autoloadPath = dirname(__DIR__, 2) . '/vendor/autoload.php';
        $scriptPath = $this->tempDir . '/worker.php';
        file_put_contents($scriptPath, <<<PHP
<?php
require {$this->varExportString($autoloadPath)};
\$conn = new CouchCMS\\Storage\\Sqlite\\SqliteConnection({$this->varExportString($this->sqlitePath)});
for (\$i = 0; \$i < 25; \$i++) {
    \$conn->transaction(static function (PDO \$pdo): void {
        \$cur = (int) \$pdo->query("SELECT v FROM settings WHERE k = 'concurrent_counter'")->fetchColumn();
        \$stmt = \$pdo->prepare("UPDATE settings SET v = :v WHERE k = 'concurrent_counter'");
        \$stmt->execute([':v' => (string) (\$cur + 1)]);
    });
}
PHP);

        $p1 = proc_open([PHP_BINARY, $scriptPath], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes1);
        $p2 = proc_open([PHP_BINARY, $scriptPath], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes2);
        self::assertIsResource($p1);
        self::assertIsResource($p2);

        $err1 = stream_get_contents($pipes1[2]);
        $err2 = stream_get_contents($pipes2[2]);
        fclose($pipes1[1]);
        fclose($pipes1[2]);
        fclose($pipes2[1]);
        fclose($pipes2[2]);
        self::assertSame(0, proc_close($p1), (string) $err1);
        self::assertSame(0, proc_close($p2), (string) $err2);

        self::assertSame('50', $repos->getSetting('concurrent_counter'));
    }

    public function testQueryAndFtsLatencyAtScale(): void
    {
        $conn = new SqliteConnection($this->sqlitePath);
        new SqliteSchema($conn)->migrate();
        $indexRepo = new SqliteIndexRepository($conn);

        $conn->transaction(static function () use ($conn): void {
            $pdo = $conn->pdo();
            $pageStmt = $pdo->prepare('INSERT INTO pages_index (id, template_name, slug, title, status, access_level, publish_date, file_mtime, file_hash) VALUES (:id, :tpl, :slug, :title, :st, 0, :pd, 1, "h")');
            $textStmt = $pdo->prepare('INSERT INTO field_index_text (page_id, field_name, field_value) VALUES (:pid, "category", :cat)');
            $ftsStmt = $pdo->prepare('INSERT INTO pages_fts (page_id, template_name, title, slug, content) VALUES (:pid, :tpl, :title, :slug, :content)');

            for ($i = 1; $i <= 2000; ++$i) {
                $cat = ($i % 5 === 0) ? 'hardware' : 'software';
                $title = 'Product Item ' . $i . ' ' . $cat;
                $slug = 'product-' . $i;
                $pd = sprintf('2026-01-%02d %02d:00:00', ($i % 28) + 1, $i % 24);
                $pageStmt->execute([':id' => $i, ':tpl' => 'catalog', ':slug' => $slug, ':title' => $title, ':st' => PageStatus::Published->value, ':pd' => $pd]);
                $textStmt->execute([':pid' => $i, ':cat' => $cat]);
                $ftsStmt->execute([':pid' => $i, ':tpl' => 'catalog', ':title' => $title, ':slug' => $slug, ':content' => 'Indexed catalog body ' . $cat]);
            }
        });

        $start = hrtime(true);
        $filtered = $indexRepo->queryPages(
            'catalog',
            AccessLevel::Anonymous->value,
            null,
            [['field' => 'category', 'op' => '=', 'value' => 'hardware']],
            'publish_date',
            'DESC',
            20,
            0,
        );
        $ftsHits = $indexRepo->searchPages('hardware', 'catalog', AccessLevel::Anonymous->value, 20, 0);
        $elapsedMs = (hrtime(true) - $start) / 1_000_000;

        self::assertSame(400, $filtered['total']);
        self::assertCount(20, $filtered['rows']);
        self::assertCount(20, $ftsHits);
        self::assertLessThan(200.0, $elapsedMs);
    }

    public function testLegacyPageSyncBridgeSyncsPageSavedAndDeletedToHybridStore(): void
    {
        $conn = new SqliteConnection($this->sqlitePath);
        new SqliteSchema($conn)->migrate();
        $fileStore = new ContentFileStore($this->tempDir . '/content');
        $indexRepo = new SqliteIndexRepository($conn);
        $sync = new ContentSyncService($fileStore, $indexRepo);
        $bridge = new LegacyPageSyncBridge($sync);

        $priceField = new class {
            public string $name = 'price';

            public string $k_type = 'text';

            public string $search_type = 'decimal';

            public bool $system = false;

            public bool $deleted = false;

            public function get_data(): string
            {
                return '29.95';
            }
        };

        $bodyField = new class {
            public string $name = 'body';

            public string $k_type = 'richtext';

            public string $search_type = 'text';

            public bool $system = false;

            public bool $deleted = false;

            public function get_data(): string
            {
                return '<p>Live admin save synced to hybrid index.</p>';
            }
        };

        $legacyPage = new class ($priceField, $bodyField) {
            public int $id = 42;

            public int $parent_id = 0;

            public string $tpl_name = 'shop.php';

            public string $tpl_title = 'Shop';

            public string $page_name = 'coffee-mug';

            public string $page_title = 'Ceramic Coffee Mug';

            public int $status = 1;

            public int $access_level = 0;

            public string $publish_date = '2026-12-04 12:00:00';

            /** @var list<object> */
            public array $fields;

            public function __construct(object $f1, object $f2)
            {
                $this->fields = [$f1, $f2];
            }
        };

        $bridge->onPageSaved($legacyPage);

        self::assertFileExists($this->tempDir . '/content/shop.php/coffee-mug/page.json');
        self::assertFileExists($this->tempDir . '/content/shop.php/coffee-mug/fields/body.html');
        self::assertSame(29.95, $indexRepo->aggregate('sum', 'shop.php', 'price', AccessLevel::Anonymous->value));

        // a page scheduled for later is only counted once its publish date has passed
        $anon = AccessLevel::Anonymous->value;
        self::assertSame(0, $indexRepo->aggregate('count', 'shop.php', null, $anon, '2026-12-04 11:59:59'));
        self::assertSame(0, $indexRepo->aggregate('count', 'shop.php', null, $anon, '2026-12-04 12:00:00'));
        self::assertSame(1, $indexRepo->aggregate('count', 'shop.php', null, $anon, '2026-12-04 12:00:01'));
        self::assertSame(0.0, $indexRepo->aggregate('sum', 'shop.php', 'price', $anon, '2026-12-04 11:59:59'));
        self::assertSame(29.95, $indexRepo->aggregate('sum', 'shop.php', 'price', $anon, '2026-12-04 12:00:01'));
        self::assertSame(1, $indexRepo->aggregate('count', 'shop.php', null, $anon, null));

        $bridge->onPageDeleted($legacyPage);

        self::assertFileDoesNotExist($this->tempDir . '/content/shop.php/coffee-mug/page.json');
        self::assertSame(0, $indexRepo->aggregate('count', 'shop.php', null, AccessLevel::Anonymous->value));
    }

    public function testRestrictedDefaultPageOfClonableTemplateStaysRestricted(): void
    {
        $conn = new SqliteConnection($this->sqlitePath);
        new SqliteSchema($conn)->migrate();
        $indexRepo = new SqliteIndexRepository($conn);
        $bridge = new LegacyPageSyncBridge(new ContentSyncService(new ContentFileStore($this->tempDir . '/content'), $indexRepo));

        // The default page of a clonable template is listed like any other page, so the level set
        // on it has to survive the projection - whether the legacy object flags it as master or not.
        foreach ([1 => 61, 0 => 62] as $isMaster => $id) {
            $page = new class ($id, $isMaster) {
                public int $parent_id = 0;

                public string $tpl_name = 'members.php';

                public string $tpl_title = 'Members';

                public bool $tpl_is_clonable = true;

                public int $tpl_access_level = 0;

                public string $page_name;

                public string $page_title = 'Default page';

                public int $status = 1;

                public int $access_level = 7;

                public string $publish_date = '2026-01-01 00:00:00';

                /** @var list<object> */
                public array $fields = [];

                public function __construct(public int $id, public int $is_master)
                {
                    $this->page_name = 'default-page-' . $id;
                }
            };
            $bridge->onPageSaved($page);
        }

        self::assertSame(0, $indexRepo->aggregate('count', 'members.php', null, AccessLevel::Anonymous->value));
        self::assertSame(0, $indexRepo->aggregate('count', 'members.php', null, AccessLevel::AuthenticatedSpecial->value));
        self::assertSame(2, $indexRepo->aggregate('count', 'members.php', null, AccessLevel::Admin->value));
    }

    public function testLegacyBridgeStripsMysqlRowLockingClauses(): void
    {
        $conn = new SqliteConnection($this->sqlitePath);
        $bridge = new LegacyDatabaseBridge($this->sqlitePath, $conn);
        $bridge->installLegacySchema('');

        $id = $bridge->insert('couch_templates', [
            'name' => 'blog.php',
            'title' => 'Blog',
        ]);
        self::assertGreaterThan(0, $id);

        $rowsForUpdate = $bridge->select('couch_templates', ['id', 'name'], "id='" . $id . "' FOR UPDATE");
        self::assertCount(1, $rowsForUpdate);
        self::assertSame('blog.php', $rowsForUpdate[0]['name']);

        $rowsShareLock = $bridge->select('couch_templates', ['id', 'name'], "id='" . $id . "' LOCK IN SHARE MODE");
        self::assertCount(1, $rowsShareLock);
        self::assertSame('blog.php', $rowsShareLock[0]['name']);

        $bridge->insert('couch_fulltext', [
            'page_id' => 101,
            'title' => 'Realschule an der Burg',
            'content' => 'Informationen zum Unterricht in Herne.',
        ]);
        $bridge->insert('couch_fulltext', [
            'page_id' => 102,
            'title' => 'Mensaplan',
            'content' => 'Mittagessen an der Schule.',
        ]);

        $searchRows = $bridge->raw_select(
            "SELECT page_id, ((MATCH(content) AGAINST ('+Schule' IN BOOLEAN MODE) * 1) + (MATCH(title) AGAINST ('+Schule' IN BOOLEAN MODE) * 1.25)) as score "
            . "FROM couch_fulltext WHERE ((MATCH(content) AGAINST ('+Schule' IN BOOLEAN MODE) * 1) + (MATCH(title) AGAINST ('+Schule' IN BOOLEAN MODE) * 1.25)) ORDER BY score DESC",
        );
        // whole words only, as in MySQL: "Realschule" is not a hit for "Schule"
        self::assertCount(1, $searchRows);
        self::assertEquals(102, $searchRows[0]['page_id']);

        $prefixRows = $bridge->raw_select(
            "SELECT page_id FROM couch_fulltext WHERE MATCH(title) AGAINST ('+real*' IN BOOLEAN MODE) OR MATCH(content) AGAINST ('+mitta*' IN BOOLEAN MODE) ORDER BY page_id",
        );
        self::assertSame([101, 102], array_map(static fn(array $r): int => is_numeric($r['page_id'] ?? null) ? (int) $r['page_id'] : 0, $prefixRows));
    }

    private function varExportString(string $value): string
    {
        return var_export($value, true);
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
