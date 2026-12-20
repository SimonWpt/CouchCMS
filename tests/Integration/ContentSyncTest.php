<?php

declare(strict_types=1);

namespace CouchCMS\Tests\Integration;

use CouchCMS\Domain\AccessLevel;
use CouchCMS\Domain\PageRecord;
use CouchCMS\Domain\PageStatus;
use CouchCMS\Domain\TemplateSchema;
use CouchCMS\Storage\Filesystem\ContentFileStore;
use CouchCMS\Storage\Filesystem\ContentSyncService;
use CouchCMS\Storage\Filesystem\LegacyPageSyncBridge;
use CouchCMS\Storage\Sqlite\SqliteConnection;
use CouchCMS\Storage\Sqlite\SqliteIndexRepository;
use CouchCMS\Storage\Sqlite\SqliteSchema;
use PDO;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * Consistency of the content/ + index projection: renames, sub-folder templates, colliding names,
 * unreadable files, inherited access levels and failure compensation.
 */
final class ContentSyncTest extends TestCase
{
    private string $tempDir;

    private string $contentDir;

    private SqliteConnection $conn;

    private ContentFileStore $fileStore;

    private SqliteIndexRepository $indexRepo;

    private ContentSyncService $sync;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/couchcms_sync_' . bin2hex(random_bytes(4));
        $this->contentDir = $this->tempDir . '/content';
        mkdir($this->contentDir, 0o750, true);

        $this->conn = new SqliteConnection($this->tempDir . '/db/couch.sqlite');
        new SqliteSchema($this->conn)->migrate();
        $this->fileStore = new ContentFileStore($this->contentDir);
        $this->indexRepo = new SqliteIndexRepository($this->conn);
        $this->sync = new ContentSyncService($this->fileStore, $this->indexRepo);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tempDir);
    }

    public function testRenameRemovesTheOldDirectoryAndKeepsTheIndexStable(): void
    {
        $this->sync->savePage($this->page(5, 'blog.php', 'old-name', title: 'First title'));
        self::assertFileExists($this->contentDir . '/blog.php/old-name/page.json');

        $this->sync->savePage($this->page(5, 'blog.php', 'new-name', title: 'First title'));

        self::assertDirectoryDoesNotExist($this->contentDir . '/blog.php/old-name');
        self::assertFileExists($this->contentDir . '/blog.php/new-name/page.json');
        self::assertSame(['new-name'], $this->indexedSlugs('blog.php'));

        // repeated syncs do not move the row around
        foreach ([1, 2] as $run) {
            $stats = $this->sync->syncAll();
            self::assertSame(['indexed' => 0, 'unchanged' => 1, 'deleted' => 0, 'warnings' => []], $stats, 'sync run ' . $run);
            self::assertSame(['new-name'], $this->indexedSlugs('blog.php'));
        }

        // the freed name can be taken by another page
        $this->sync->savePage($this->page(6, 'blog.php', 'old-name'));
        self::assertSame([5 => 'new-name', 6 => 'old-name'], $this->indexedSlugsById('blog.php'));
    }

    public function testSyncIgnoresAStaleDirectoryOfTheSameIdInsteadOfFlippingTheRow(): void
    {
        $this->sync->savePage($this->page(5, 'blog.php', 'new-name'));

        // a left-over of a rename made before stale directories were cleaned up: same id, older file
        $stale = $this->contentDir . '/blog.php/old-name';
        mkdir($stale, 0o750, true);
        $json = (string) file_get_contents($this->contentDir . '/blog.php/new-name/page.json');
        file_put_contents($stale . '/page.json', str_replace('"new-name"', '"old-name"', $json));
        touch($stale . '/page.json', time() - 3600);

        foreach ([1, 2] as $run) {
            $stats = $this->sync->syncAll();
            self::assertSame(0, $stats['indexed'], 'sync run ' . $run);
            self::assertSame(1, $stats['unchanged']);
            self::assertSame(0, $stats['deleted']);
            self::assertCount(1, $stats['warnings']);
            self::assertStringContainsString('blog.php/old-name', $stats['warnings'][0]);
            self::assertSame([5 => 'new-name'], $this->indexedSlugsById('blog.php'));
        }
    }

    public function testUpsertSurvivesARowThatStillHoldsTheSlugUnderAnotherId(): void
    {
        $this->sync->savePage($this->page(7, 'blog.php', 'taken'));

        // id 8 now owns the name (page 7 was removed or renamed without the index noticing)
        $this->sync->savePage($this->page(8, 'blog.php', 'taken', title: 'Successor'));

        self::assertSame([8 => 'taken'], $this->indexedSlugsById('blog.php'));
        self::assertSame(1, $this->indexRepo->aggregate('count', 'blog.php', null, 0));
        $hits = $this->indexRepo->searchPages('Successor', 'blog.php', 0);
        self::assertCount(1, $hits);
    }

    public function testTemplateInSubfolderUsesOneMappingForSaveSyncAndListing(): void
    {
        $schema = new TemplateSchema(name: 'news/index.php', title: 'News', clonable: true);
        $this->sync->saveSchema($schema);
        $this->sync->savePage($this->page(1, 'news/index.php', 'first'), $schema);
        $this->sync->savePage($this->page(2, 'news/index.php', 'second'), $schema);

        self::assertFileExists($this->contentDir . '/news~2findex.php/_schema.json');
        self::assertFileExists($this->contentDir . '/news~2findex.php/first/page.json');
        self::assertDirectoryDoesNotExist($this->contentDir . '/news');

        // the real name is what every consumer sees
        self::assertSame(['news/index.php'], $this->fileStore->listTemplates());
        self::assertSame(['first', 'second'], $this->fileStore->listPageSlugs('news/index.php'));
        self::assertNotNull($this->fileStore->loadSchema('news/index.php'));
        self::assertNotNull($this->fileStore->loadPage('news/index.php', 'first'));

        // nothing is re-indexed when nothing changed
        $stats = $this->sync->syncAll();
        self::assertSame(0, $stats['indexed']);
        self::assertSame(2, $stats['unchanged']);
        self::assertSame(0, $stats['deleted']);
        self::assertSame([], $stats['warnings']);

        // the index can be queried by the real template name (what export:static does)
        $rows = $this->indexRepo->queryPages('news/index.php', 0);
        self::assertSame(2, $rows['total']);

        // a deletion on disk propagates
        $this->removeDirectory($this->contentDir . '/news~2findex.php/second');
        $stats = $this->sync->syncAll();
        self::assertSame(1, $stats['deleted']);
        self::assertSame(['first'], $this->indexedSlugs('news/index.php'));

        // ... and so does the removal of the whole template directory
        $this->removeDirectory($this->contentDir . '/news~2findex.php');
        $stats = $this->sync->syncAll();
        self::assertSame(1, $stats['deleted']);
        self::assertSame([], $this->indexedSlugs('news/index.php'));
    }

    public function testDirectoryMappingIsInjectiveAndReversible(): void
    {
        $names = [
            'draft-x', '_draft-x', '-draft-x', 'draft-x-', 'draft-x_', '__draft-x', '--', '-', '_', '__', 'a_b', 'a-b',
            '.hidden', 'trailing.', 'a..b', 'news/index.php', 'news-index.php', 'news~2findex.php', 'a b', 'ä', 'A', 'a',
            str_repeat('x', 300), str_repeat('x', 299) . 'y',
        ];

        $seen = [];
        foreach ($names as $name) {
            $segment = $this->fileStore->encodeSegment($name);
            self::assertMatchesRegularExpression('/^[A-Za-z0-9~-][A-Za-z0-9._~-]*$/', $segment, $name);
            self::assertLessThanOrEqual(200, strlen($segment));
            self::assertArrayNotHasKey($segment, $seen, sprintf('"%s" collides with "%s"', $name, $seen[$segment] ?? ''));
            $seen[$segment] = $name;
            if (strlen($name) < 100) {
                self::assertSame($name, $this->fileStore->decodeSegment($segment));
            }
        }

        // ordinary names stay readable
        self::assertSame('my-page_1', $this->fileStore->encodeSegment('my-page_1'));
        self::assertSame('blog.php', $this->fileStore->encodeSegment('blog.php'));
        self::assertSame('~5fdraft-x', $this->fileStore->encodeSegment('_draft-x'));
        self::assertNull($this->fileStore->decodeSegment('_draft-x'));
    }

    public function testPagesWithCollidingLookingNamesKeepSeparateDirectories(): void
    {
        $this->sync->savePage($this->page(8, 'blog.php', '_draft-x', title: 'Eight'));
        $this->sync->savePage($this->page(9, 'blog.php', 'draft-x', title: 'Nine'));
        $this->sync->savePage($this->page(10, 'blog.php', '--', title: 'Ten'));

        self::assertSame('Eight', $this->fileStore->loadPage('blog.php', '_draft-x')?->title);
        self::assertSame('Nine', $this->fileStore->loadPage('blog.php', 'draft-x')?->title);
        self::assertSame('Ten', $this->fileStore->loadPage('blog.php', '--')?->title);
        self::assertSame(['--', '_draft-x', 'draft-x'], $this->fileStore->listPageSlugs('blog.php'));

        $stats = $this->sync->syncAll();
        self::assertSame(0, $stats['deleted']);
        self::assertSame(3, $stats['unchanged']);
        self::assertSame([8 => '_draft-x', 9 => 'draft-x', 10 => '--'], $this->indexedSlugsById('blog.php'));

        // deleting page 8 leaves page 9 alone
        $this->sync->deletePage('blog.php', '_draft-x', 8);
        self::assertNull($this->fileStore->loadPage('blog.php', '_draft-x'));
        self::assertSame('Nine', $this->fileStore->loadPage('blog.php', 'draft-x')?->title);
        self::assertSame([9 => 'draft-x', 10 => '--'], $this->indexedSlugsById('blog.php'));
    }

    public function testDeleteNeverRemovesADirectoryThatBelongsToAnotherPageId(): void
    {
        $this->sync->savePage($this->page(9, 'blog.php', 'draft-x', title: 'Nine'));

        // a delete for page 8 that names page 9's directory
        self::assertFalse($this->fileStore->deletePage('blog.php', 'draft-x', 8));
        $this->sync->deletePage('blog.php', 'draft-x', 8);

        self::assertFileExists($this->contentDir . '/blog.php/draft-x/page.json');
        self::assertSame([9 => 'draft-x'], $this->indexedSlugsById('blog.php'));

        // the legacy hook passes the id of the page being deleted
        $bridge = new LegacyPageSyncBridge($this->sync);
        $bridge->onPageDeleted($this->legacyPage(['id' => 8, 'tpl_name' => 'blog.php', 'page_name' => 'draft-x']));
        self::assertFileExists($this->contentDir . '/blog.php/draft-x/page.json');

        $bridge->onPageDeleted($this->legacyPage(['id' => 9, 'tpl_name' => 'blog.php', 'page_name' => 'draft-x']));
        self::assertDirectoryDoesNotExist($this->contentDir . '/blog.php/draft-x');
        self::assertSame([], $this->indexedSlugsById('blog.php'));
    }

    public function testInvalidFilesAreSkippedAndReportedWithoutStoppingTheSync(): void
    {
        $blog = new TemplateSchema(name: 'blog.php', title: 'Blog', clonable: true);
        $this->sync->saveSchema($blog);
        $this->sync->savePage($this->page(1, 'blog.php', 'good'), $blog);
        $this->sync->savePage($this->page(2, 'blog.php', 'broken'), $blog);
        $shop = new TemplateSchema(name: 'shop.php', title: 'Shop', clonable: true);
        $this->sync->saveSchema($shop);
        $this->sync->savePage($this->page(3, 'shop.php', 'mug', title: 'Mug'), $shop);
        $this->sync->savePage($this->page(4, 'zebra.php', 'last', title: 'Before edit'));

        // hand edits gone wrong: one page file, one schema file
        file_put_contents($this->contentDir . '/blog.php/broken/page.json', '{"id": 2, "slug": "broken", ');
        file_put_contents($this->contentDir . '/shop.php/_schema.json', 'not json at all');
        // ... and a valid edit in a template that is processed after the broken ones
        $zebra = $this->contentDir . '/zebra.php/last/page.json';
        file_put_contents($zebra, str_replace('Before edit', 'After edit', (string) file_get_contents($zebra)));

        $stats = $this->sync->syncAll();

        self::assertCount(2, $stats['warnings']);
        $allWarnings = implode("\n", $stats['warnings']);
        self::assertStringContainsString('blog.php/broken/page.json', $allWarnings);
        self::assertStringContainsString('shop.php/_schema.json', $allWarnings);

        // everything else was synchronized
        self::assertSame(1, $stats['indexed']);
        self::assertSame(2, $stats['unchanged']);
        self::assertSame(0, $stats['deleted']);
        $hits = $this->indexRepo->searchPages('After edit', 'zebra.php', 0);
        self::assertCount(1, $hits);

        // the unreadable page keeps its last known index row; reading it yields null instead of an exception
        self::assertSame([1 => 'good', 2 => 'broken'], $this->indexedSlugsById('blog.php'));
        self::assertNull($this->fileStore->loadPage('blog.php', 'broken'));
        self::assertNull($this->fileStore->loadSchema('shop.php'));
        self::assertSame([3 => 'mug'], $this->indexedSlugsById('shop.php'));
        self::assertSame(['blog.php', 'shop.php', 'zebra.php'], $this->fileStore->listTemplates());
    }

    public function testTemplateAndFolderLevelsAreStoredAsTheEffectivePageLevel(): void
    {
        $bridge = new LegacyPageSyncBridge($this->sync);

        // template requires admin; the page itself is "public"
        $bridge->onPageSaved($this->legacyPage([
            'id' => 1,
            'tpl_name' => 'members.php',
            'tpl_access_level' => 7,
            'tpl_is_clonable' => 1,
            'page_name' => 'secret',
            'access_level' => 0,
            'fields' => [$this->legacyField('price', 'text', 'decimal', '100')],
        ]));
        // folder requires level 4, template is public
        $bridge->onPageSaved($this->legacyPage([
            'id' => 2,
            'tpl_name' => 'blog.php',
            'tpl_is_clonable' => 1,
            'page_name' => 'in-folder',
            'access_level' => 0,
            'page_folder_id' => 3,
            'folder' => new class {
                public int $id = 3;

                public string $name = 'internal';

                public int $access_level = 4;
            },
            'fields' => [$this->legacyField('price', 'text', 'decimal', '10')],
        ]));
        // nothing inherited: the page's own (custom) level counts
        $bridge->onPageSaved($this->legacyPage([
            'id' => 3,
            'tpl_name' => 'blog.php',
            'tpl_is_clonable' => 1,
            'page_name' => 'custom-level',
            'access_level' => 5,
            'fields' => [$this->legacyField('price', 'text', 'decimal', '1')],
        ]));

        self::assertSame(7, $this->indexedLevel(1));
        self::assertSame(4, $this->indexedLevel(2));
        self::assertSame(5, $this->indexedLevel(3));
        self::assertSame('internal', $this->fileStore->loadPage('blog.php', 'in-folder')?->folderPath);

        // cms:aggregate leaks neither counts nor sums
        self::assertSame(0, $this->indexRepo->aggregate('count', 'members.php', null, AccessLevel::Anonymous->value));
        self::assertSame(0.0, $this->indexRepo->aggregate('sum', 'members.php', 'price', AccessLevel::AuthenticatedSpecial->value));
        self::assertSame(100.0, $this->indexRepo->aggregate('sum', 'members.php', 'price', AccessLevel::Admin->value));
        self::assertSame(0, $this->indexRepo->aggregate('count', 'blog.php', null, AccessLevel::Anonymous->value));
        self::assertSame(10.0, $this->indexRepo->aggregate('sum', 'blog.php', 'price', AccessLevel::AuthenticatedSpecial->value));
        self::assertSame(11.0, $this->indexRepo->aggregate('sum', 'blog.php', 'price', 5));
        self::assertSame([], $this->indexRepo->queryPages('members.php', AccessLevel::AuthenticatedSpecial->value)['rows']);

        // a custom level is never rounded down to a less restrictive one
        $reloaded = $this->fileStore->loadPage('blog.php', 'custom-level');
        self::assertNotNull($reloaded);
        self::assertSame(5, $reloaded->requiredLevel);
        self::assertSame(AccessLevel::Admin, $reloaded->accessLevel);
        self::assertSame(AccessLevel::Admin, AccessLevel::forRequirement(5));
        self::assertSame(AccessLevel::Authenticated, AccessLevel::forRequirement(1));
        self::assertSame(AccessLevel::AuthenticatedSpecial, AccessLevel::fromRaw(5), 'a user with a custom level is not promoted');
        self::assertSame(5, TemplateSchema::fromArray(['name' => 't', 'access_level' => 5])->requiredLevel);

        // legacy rule in one place
        self::assertSame(7, AccessLevel::effectiveRequirement(0, 7, 4));
        self::assertSame(4, AccessLevel::effectiveRequirement(0, 0, 4));
        self::assertSame(2, AccessLevel::effectiveRequirement(2, 0, 0));
        self::assertSame(7, AccessLevel::effectiveRequirement(2, 7, 0), 'an inherited level replaces the own one');

        // a template level raised later protects pages that were not saved again
        $this->sync->saveSchema(new TemplateSchema(name: 'blog.php', clonable: true, accessLevel: AccessLevel::SuperAdmin));
        self::assertSame(0, $this->indexRepo->aggregate('count', 'blog.php', null, AccessLevel::Admin->value));
        self::assertSame([], $this->indexRepo->searchPages('custom-level', 'blog.php', AccessLevel::Admin->value));
        self::assertSame(2, $this->indexRepo->aggregate('count', 'blog.php', null, AccessLevel::SuperAdmin->value));
    }

    public function testFilesAreRestoredWhenTheIndexWriteFails(): void
    {
        $this->sync->savePage($this->page(1, 'blog.php', 'kept', title: 'Original', fields: ['body' => '<p>original body</p>', 'note' => 'n1']));
        $pageJson = $this->contentDir . '/blog.php/kept/page.json';
        $bodyFile = $this->contentDir . '/blog.php/kept/fields/body.html';
        $originalJson = (string) file_get_contents($pageJson);

        // make every index write fail
        $this->conn->pdo()->exec('DROP TABLE field_index_text');

        $failure = null;
        try {
            $this->sync->savePage($this->page(1, 'blog.php', 'kept', title: 'Changed', fields: ['body' => '<p>changed body</p>', 'extra' => "<p>new\nfile</p>"]));
        } catch (Throwable $e) {
            $failure = $e;
        }
        self::assertNotNull($failure, 'the failure is reported to the caller');
        self::assertSame($originalJson, (string) file_get_contents($pageJson));
        self::assertSame('<p>original body</p>', (string) file_get_contents($bodyFile));
        self::assertFileDoesNotExist($this->contentDir . '/blog.php/kept/fields/extra.html');
        self::assertSame('Original', $this->indexedTitle(1), 'the index write is undone as a whole');

        // a page that did not exist before leaves nothing behind
        $failure = null;
        try {
            $this->sync->savePage($this->page(2, 'blog.php', 'never-there'));
        } catch (Throwable $e) {
            $failure = $e;
        }
        self::assertNotNull($failure);
        self::assertDirectoryDoesNotExist($this->contentDir . '/blog.php/never-there');
        self::assertSame([1 => 'kept'], $this->indexedSlugsById('blog.php'));

        // a failed rename keeps the old directory and the old row
        $failure = null;
        try {
            $this->sync->savePage($this->page(1, 'blog.php', 'renamed', title: 'Original'));
        } catch (Throwable $e) {
            $failure = $e;
        }
        self::assertNotNull($failure);
        self::assertFileExists($pageJson);
        self::assertDirectoryDoesNotExist($this->contentDir . '/blog.php/renamed');
    }

    public function testFailedIndexWriteInsideAnOpenTransactionLeavesThatTransactionUsable(): void
    {
        $this->sync->savePage($this->page(1, 'blog.php', 'kept', title: 'Original'));
        $pdo = $this->conn->pdo();
        $pdo->exec('DROP TABLE field_index_numeric');

        // the legacy page save has its own transaction open while the listener runs
        $pdo->exec('BEGIN IMMEDIATE');
        $pdo->exec("INSERT INTO settings (k, v) VALUES ('legacy_write', 'yes')");

        $failure = null;
        try {
            $this->sync->savePage($this->page(1, 'blog.php', 'kept', title: 'Changed'));
        } catch (Throwable $e) {
            $failure = $e; // couch/header.php catches and logs this
        }
        self::assertNotNull($failure);
        self::assertTrue($pdo->inTransaction(), 'the outer transaction is still open');

        $pdo->exec('COMMIT');

        self::assertSame('Original', $this->indexedTitle(1), 'no half-written index row was committed');
        $stmt = $pdo->query("SELECT v FROM settings WHERE k = 'legacy_write'");
        self::assertNotFalse($stmt);
        self::assertSame('yes', $stmt->fetchColumn(), 'the legacy write itself is committed');
    }

    public function testInvalidUtf8AndUnusualNamesDoNotFailTheSave(): void
    {
        $bridge = new LegacyPageSyncBridge($this->sync);
        $bridge->onPageSaved($this->legacyPage([
            'id' => 11,
            'tpl_name' => 'blog.php',
            'page_name' => '--',
            'page_title' => "Caf\xE9 latin1",
            'fields' => [
                $this->legacyField('summary', 'text', 'text', "na\xEFve \xFF bytes"),
                $this->legacyField('body', 'richtext', 'text', "<p>broken \xC3 sequence</p>"),
            ],
        ]));

        $pageJson = $this->contentDir . '/blog.php/--/page.json';
        self::assertFileExists($pageJson);
        $decoded = json_decode((string) file_get_contents($pageJson), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertSame('--', $decoded['slug']);
        self::assertSame("Caf\u{FFFD} latin1", $decoded['title']);
        self::assertIsArray($decoded['fields']);
        self::assertSame("na\u{FFFD}ve \u{FFFD} bytes", $decoded['fields']['summary']);
        // extracted fields keep their bytes
        self::assertSame("<p>broken \xC3 sequence</p>", file_get_contents($this->contentDir . '/blog.php/--/fields/body.html'));

        self::assertSame([11 => '--'], $this->indexedSlugsById('blog.php'));
        $stats = $this->sync->syncAll();
        self::assertSame([], $stats['warnings']);
        self::assertSame(1, $stats['unchanged']);
    }

    public function testFilesAndDirectoriesHonourTheUmaskSoAGroupCanBeShared(): void
    {
        $previous = umask(0o007);
        try {
            $conn = new SqliteConnection($this->tempDir . '/shared/db/couch.sqlite');
            new SqliteSchema($conn)->migrate();
            $store = new ContentFileStore($this->tempDir . '/shared/content');
            $sync = new ContentSyncService($store, new SqliteIndexRepository($conn));
            $sync->savePage($this->page(1, 'blog.php', 'perm', fields: ['body' => '<p>x</p>']));
        } finally {
            umask($previous);
        }

        self::assertSame(0o660, fileperms($this->tempDir . '/shared/db/couch.sqlite') & 0o777);
        self::assertSame(0o770, fileperms($this->tempDir . '/shared/db') & 0o777);
        self::assertSame(0o770, fileperms($this->tempDir . '/shared/content/blog.php/perm') & 0o777);
        self::assertSame(0o660, fileperms($this->tempDir . '/shared/content/blog.php/perm/page.json') & 0o777);
        self::assertSame(0o660, fileperms($this->tempDir . '/shared/content/blog.php/perm/fields/body.html') & 0o777);
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function page(int $id, string $template, string $slug, string $title = '', array $fields = [], int $level = 0): PageRecord
    {
        return new PageRecord(
            id: $id,
            templateName: $template,
            slug: $slug,
            title: $title !== '' ? $title : 'Page ' . $id,
            status: PageStatus::Published,
            accessLevel: $level,
            publishDate: '2026-12-01 10:00:00',
            fields: $fields,
        );
    }

    /**
     * Stand-in for a legacy KWebpage: public properties only, like the object the page_saved hook receives.
     *
     * @param array<string, mixed> $props
     */
    private function legacyPage(array $props): object
    {
        $page = new \stdClass();
        $defaults = [
            'parent_id' => 0,
            'tpl_title' => 'Template',
            'page_title' => 'Title',
            'status' => 1,
            'access_level' => 0,
            'publish_date' => '2026-12-04 12:00:00',
            'fields' => [],
        ];
        foreach ($props + $defaults as $name => $value) {
            $page->{$name} = $value;
        }

        return $page;
    }

    private function legacyField(string $name, string $type, string $searchType, string $data): object
    {
        return new class ($name, $type, $searchType, $data) {
            public bool $system = false;

            public bool $deleted = false;

            public function __construct(
                public string $name,
                public string $k_type,
                public string $search_type,
                private readonly string $value,
            ) {}

            public function get_data(): string
            {
                return $this->value;
            }
        };
    }

    /**
     * @return list<string>
     */
    private function indexedSlugs(string $template): array
    {
        return array_values($this->indexedSlugsById($template));
    }

    /**
     * @return array<int, string>
     */
    private function indexedSlugsById(string $template): array
    {
        $stmt = $this->conn->pdo()->prepare('SELECT id, slug FROM pages_index WHERE template_name = :tpl ORDER BY id');
        $stmt->execute([':tpl' => $template]);
        $result = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            self::assertIsArray($row);
            self::assertIsNumeric($row['id']);
            self::assertIsString($row['slug']);
            $result[(int) $row['id']] = $row['slug'];
        }

        return $result;
    }

    private function indexedLevel(int $id): int
    {
        $stmt = $this->conn->pdo()->prepare('SELECT access_level FROM pages_index WHERE id = :id');
        $stmt->execute([':id' => $id]);
        $value = $stmt->fetchColumn();
        self::assertIsNumeric($value);

        return (int) $value;
    }

    private function indexedTitle(int $id): string
    {
        $stmt = $this->conn->pdo()->prepare('SELECT title FROM pages_index WHERE id = :id');
        $stmt->execute([':id' => $id]);
        $value = $stmt->fetchColumn();
        self::assertIsString($value);

        return $value;
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $item) {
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
