<?php

declare(strict_types=1);

namespace CouchCMS\Tests\Integration;

use CouchCMS\Storage\Sqlite\LegacyDatabaseBridge;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

/**
 * The legacy code under couch/ talks MySQL to the bridge. These tests pin down the parts of that
 * contract that are easy to break: quoting, the KDB API semantics and the MySQL dialect emulation.
 */
final class LegacyDatabaseBridgeTest extends TestCase
{
    private string $tempDir;

    private string $sqlitePath;

    private LegacyDatabaseBridge $db;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/couchcms_bridge_' . bin2hex(random_bytes(4));
        mkdir($this->tempDir . '/database', 0o750, true);
        $this->sqlitePath = $this->tempDir . '/database/couch.sqlite';

        $this->db = new LegacyDatabaseBridge($this->sqlitePath);
        $this->db->connect();
        $this->db->installLegacySchema();
    }

    protected function tearDown(): void
    {
        unset($this->db);
        gc_collect_cycles();
        $this->removeDirectory($this->tempDir);
    }

    public function testSanitizedValuesCannotBreakOutOfTheirLiteral(): void
    {
        $this->seedUsers();

        // A value ending in a backslash followed by a second sanitized value used to turn the second
        // value into SQL (authentication bypass / data disclosure).
        $clause = "name='" . $this->db->sanitize('nobody\\') . "' AND email='" . $this->db->sanitize(' OR 1=1 -- ') . "'";
        self::assertSame([], $this->db->select('couch_users', ['name'], $clause));

        foreach (['x\\', "\\' OR 1=1 -- ", "' OR '1'='1", "a\\\\' OR 1=1 --", "\0' OR 1=1 --"] as $hostile) {
            $rows = $this->db->select('couch_users', ['name'], "name='" . $this->db->sanitize($hostile) . "'");
            self::assertSame([], $rows, 'hostile value: ' . addcslashes($hostile, "\0..\37"));
        }
    }

    public function testValuesRoundTripUnchangedAndLiteralsAreNeverRewritten(): void
    {
        $title = 'C:\\dir\\ LIMIT 5, 10 MATCH(a) AGAINST (\'x\') RAND() || "q" -- /* c */ FOR UPDATE';
        $this->db->insert('couch_pages', ['template_id' => 1, 'page_name' => 'p1', 'page_title' => $title]);

        $rows = $this->db->select('couch_pages', ['page_title'], "page_title='" . $this->db->sanitize($title) . "'");
        self::assertCount(1, $rows);
        self::assertSame($title, $rows[0]['page_title']);

        $this->db->update('couch_pages', ['page_title' => "it's 100% \\ done"], "page_name='p1'");
        $rows = $this->db->select('couch_pages', ['page_title'], "page_name='p1'");
        self::assertSame("it's 100% \\ done", $rows[0]['page_title']);
    }

    public function testNamesAreCaseInsensitiveAndUnique(): void
    {
        $this->seedUsers();

        self::assertCount(1, $this->db->select('couch_users', ['id'], "name='ADMIN'"));
        self::assertCount(1, $this->db->select('couch_users', ['id'], "email='A@X.TEST'"));

        foreach ([['name' => 'Bob', 'email' => 'other@x.test'], ['name' => 'carol', 'email' => 'B@x.test']] as $duplicate) {
            try {
                $this->db->insert('couch_users', $duplicate + ['password' => 'x']);
                self::fail('duplicate user was accepted: ' . $duplicate['name']);
            } catch (PDOException) {
                // expected
            }
        }

        $this->db->insert('couch_templates', ['name' => 'index.php']);
        $this->expectException(PDOException::class);
        $this->db->insert('couch_templates', ['name' => 'Index.php']);
    }

    public function testRawSelectCanKeyRowsByColumnLikeLegacyKdb(): void
    {
        $this->seedUsers();

        $byName = $this->db->raw_select('SELECT * FROM couch_users ORDER BY id', 'name');
        self::assertSame(['admin', 'bob'], array_keys($byName));
        self::assertSame('b@x.test', $byName['bob']['email']);

        $plain = $this->db->raw_select('SELECT name FROM couch_users ORDER BY id');
        self::assertSame([0, 1], array_keys($plain));
    }

    public function testEmptyValuesAreCoercedLikeNonStrictMysql(): void
    {
        $this->db->insert('couch_comments', ['tpl_id' => 1, 'page_id' => 1, 'user_id' => '', 'name' => null, 'data' => 'hi', 'date' => '']);
        $rows = $this->db->select('couch_comments', ['user_id', 'name', 'date'], 'user_id=0');
        self::assertCount(1, $rows);
        self::assertSame('', $rows[0]['name']);
        self::assertSame('0000-00-00 00:00:00', $rows[0]['date']);

        $this->db->insert('couch_pages', ['template_id' => 1, 'page_name' => 'draft']);
        $rows = $this->db->select('couch_pages', ['publish_date'], "page_name='draft'");
        self::assertSame('0000-00-00 00:00:00', $rows[0]['publish_date']);
    }

    public function testTransactionsAreReferenceCountedWithForceAndSavepoints(): void
    {
        $observer = new PDO('sqlite:' . $this->sqlitePath);
        $count = static function () use ($observer): int {
            $stmt = $observer->query('SELECT COUNT(*) FROM couch_settings');
            self::assertNotFalse($stmt);

            return (int) $stmt->fetchColumn();
        };

        // commit(1) ends the transaction regardless of the nesting depth
        $this->db->begin();
        $this->db->begin();
        $this->db->insert('couch_settings', ['k_key' => 'a', 'k_value' => '1']);
        $this->db->commit(1);
        self::assertSame(0, $this->db->ref);
        self::assertSame(1, $count());

        // an inner rollback only undoes the inner level
        $this->db->begin();
        $this->db->insert('couch_settings', ['k_key' => 'b', 'k_value' => '1']);
        $this->db->begin();
        $this->db->insert('couch_settings', ['k_key' => 'c', 'k_value' => '1']);
        $this->db->rollback();
        self::assertSame(1, $count(), 'outer transaction must still be open');
        $this->db->commit();
        self::assertSame(2, $count());
        self::assertSame([], $this->db->select('couch_settings', ['k_key'], "k_key='c'"));

        // rollback(1) discards everything
        $this->db->begin();
        $this->db->begin();
        $this->db->insert('couch_settings', ['k_key' => 'd', 'k_value' => '1']);
        $this->db->rollback(1);
        self::assertSame(0, $this->db->ref);
        self::assertSame(2, $count());

        // unbalanced calls are harmless
        $this->db->commit();
        $this->db->rollback();
        self::assertSame(0, $this->db->ref);

        self::assertSame(0, $this->db->delete('couch_settings', ''), 'an empty clause must never delete the whole table');
        self::assertSame(2, $count());
    }

    public function testMysqlDialectEmulation(): void
    {
        $this->db->insert('couch_templates', ['name' => 'index.php']);
        $this->db->insert('couch_templates', ['name' => 'tile.php', 'type' => 'tile']);
        self::assertCount(1, $this->db->select('couch_templates', ['name'], "hidden < 2 and (ISNULL(type) || type='')"));

        foreach ([['2026-01-05 10:00:00', 'a1'], ['2026-01-20 10:00:00', 'a2'], ['2026-03-02 10:00:00', 'a3'], ['2025-12-31 10:00:00', 'a4']] as [$date, $name]) {
            $this->db->insert('couch_pages', ['template_id' => 2, 'page_name' => $name, 'page_title' => $name, 'publish_date' => $date]);
        }

        $archives = $this->db->raw_select(
            'SELECT COUNT(*) AS cnt FROM couch_pages WHERE template_id=2 GROUP BY YEAR(publish_date), MONTH(publish_date) ORDER BY publish_date',
        );
        self::assertEquals([1, 2, 1], array_column($archives, 'cnt'));

        $first = array_column($this->db->raw_select('SELECT page_name FROM couch_pages WHERE template_id=2 ORDER BY RAND(4711) LIMIT 0, 3'), 'page_name');
        $second = array_column($this->db->raw_select('SELECT page_name FROM couch_pages WHERE template_id=2 ORDER BY RAND(4711) LIMIT 0, 3'), 'page_name');
        self::assertCount(3, $first);
        self::assertSame($first, $second, 'RAND(seed) must give a stable order so pagination works');
        self::assertCount(2, $this->db->raw_select('SELECT page_name FROM couch_pages ORDER BY RAND() LIMIT 2'));

        self::assertCount(4, $this->db->raw_select("#labelled query\r\nSELECT id FROM couch_pages WHERE template_id=2"));

        $this->db->_query('SELECT SQL_CALC_FOUND_ROWS id FROM couch_pages WHERE template_id=2 ORDER BY id LIMIT 1, 2');
        self::assertEquals(4, $this->db->raw_select('SELECT FOUND_ROWS() AS cnt')[0]['cnt']);

        // MySQL treats "..." as a string literal
        $this->db->insert('couch_settings', ['k_key' => 'gc_jobs_1_a', 'k_value' => "it's"]);
        self::assertCount(1, $this->db->select('couch_settings', ['k_key'], 'k_key like "gc_jobs_1_%" ORDER BY k_key ASC'));
        self::assertCount(1, $this->db->select('couch_settings', ['k_key'], 'k_value = "it\'s"'));

        self::assertEquals(-1.0, $this->db->raw_select('SELECT TRUNCATE(-1.5, 0) AS v')[0]['v']);
        self::assertEquals(2.34, $this->db->raw_select('SELECT TRUNCATE(2.349, 2) AS v')[0]['v']);
    }

    public function testSearchAndLikeFoldNonAsciiCase(): void
    {
        $this->db->insert('couch_fulltext', [
            'page_id' => 1,
            'title' => 'Über uns',
            'content' => 'Ärger im Paradies, Öffnungszeiten täglich.',
        ]);

        $hits = function (string $keywords): int {
            $kw = $this->db->sanitize($keywords);

            return count($this->db->raw_select(
                "SELECT page_id FROM couch_fulltext cf WHERE ((MATCH(cf.content) AGAINST ('{$kw}' IN BOOLEAN MODE) * 1) + (MATCH(cf.title) AGAINST ('{$kw}' IN BOOLEAN MODE) * 1.25))",
            ));
        };

        self::assertSame(1, $hits('+über'));
        self::assertSame(1, $hits('+uber'), 'accents make no difference (utf8_general_ci)');
        self::assertSame(0, $hits('+offnung'), 'whole words only');
        self::assertSame(1, $hits('+offnung*'));
        self::assertSame(1, $hits('+ÄRGER'));
        self::assertSame(1, $hits('+öffnungszeiten'));
        self::assertSame(1, $hits('+paradies +täglich'));
        self::assertSame(0, $hits('+paradies -täglich'));
        self::assertSame(0, $hits('+giraffe'));
        self::assertSame(0, $hits("+o'neil\\"), 'quotes and backslashes in search terms are data');

        self::assertCount(1, $this->db->select('couch_fulltext', ['page_id'], "title LIKE '%über%'"));
        self::assertCount(1, $this->db->select('couch_fulltext', ['page_id'], "title LIKE 'ÜBER U_S'"));
        self::assertCount(0, $this->db->select('couch_fulltext', ['page_id'], "title LIKE '100\\%' ESCAPE '\\'"));
    }

    public function testSearchResultsAreRankedByRelevance(): void
    {
        $texts = [
            1 => ['Sommerfest', 'Das Sommerfest der Schule findet im Juli statt.'],
            2 => ['Schule', 'Schule, Schule und nochmals Schule: alles über unsere Schule.'],
            3 => ['Mensa', 'Der Speiseplan der Mensa hängt aus.'],
            4 => ['Anfahrt', 'So finden Sie den Weg zum Sommerfest und zum Parkplatz.'],
            5 => ['Impressum', 'Angaben zum Betreiber dieser Seiten.'],
            6 => ['Kontakt', 'Telefon und Sprechzeiten des Sekretariats.'],
        ];
        foreach ($texts as $id => [$title, $content]) {
            $this->db->insert('couch_fulltext', ['page_id' => $id, 'title' => $title, 'content' => $content]);
        }

        // the query of <cms:search>: relevance in natural language mode, selection in boolean mode
        $search = function (string $keywords): array {
            $kw = $this->db->sanitize($keywords);
            $rows = $this->db->raw_select(
                "SELECT cf.page_id, ((MATCH(cf.content) AGAINST ('{$kw}') * 1) + (MATCH(cf.title) AGAINST ('{$kw}') * 1.25)) as score "
                . 'FROM couch_fulltext cf '
                . "WHERE ((MATCH(cf.content) AGAINST ('{$kw}' IN BOOLEAN MODE) * 1) + (MATCH(cf.title) AGAINST ('{$kw}' IN BOOLEAN MODE) * 1.25)) "
                . 'ORDER BY score DESC',
            );

            return array_map(static fn(array $r): int => is_numeric($r['page_id'] ?? null) ? (int) $r['page_id'] : 0, $rows);
        };

        self::assertSame([2, 1], $search('+schule'), 'the page about the school comes first');
        self::assertSame([1, 4], $search('+sommerfest'), 'a hit in the title outweighs one in the text');
        self::assertSame([1], $search('+sommerfest +schule'));
        // as in MySQL each column is judged on its own: the title of page 1 has the word and not the excluded one
        self::assertSame([1, 4], $search('+sommerfest -schule'));
        self::assertSame([1], $search('+sommerfest -parkplatz'));
        self::assertSame([], $search('+sommer'));
        self::assertSame([1, 4], $search('+sommer*'));
        self::assertSame([3], $search('+"Speiseplan +der +Mensa"'));
        self::assertSame([], $search('+"Mensa +Speiseplan"'));
    }

    public function testCompatibilityFunctionsExistOnEveryNewConnection(): void
    {
        // Regression: registration was remembered per object id, which PHP reuses after a connection is freed.
        for ($i = 0; $i < 4; ++$i) {
            $bridge = new LegacyDatabaseBridge($this->tempDir . '/database/second.sqlite');
            $bridge->connect();
            $row = $bridge->raw_select("SELECT TRUNCATE(2.9, 0) AS v, YEAR('2026-01-01') AS y")[0];
            self::assertEquals(2.0, $row['v']);
            self::assertEquals(2026, $row['y']);
            unset($bridge);
            gc_collect_cycles();
        }
    }

    public function testNamedLocksAreExclusiveAndCleanedUp(): void
    {
        $other = new LegacyDatabaseBridge($this->sqlitePath);
        $other->connect();

        self::assertSame(1, $this->db->get_lock('job'));
        self::assertSame(0, $this->db->get_lock('job'), 'a lock that is already held is not handed out twice');
        self::assertSame(0, $other->get_lock('job'));
        self::assertSame(0, $other->is_free_lock('job'));

        self::assertSame(1, $this->db->release_lock('job'));
        self::assertSame(1, $other->is_free_lock('job'));
        self::assertSame(1, $other->get_lock('job'));
        self::assertSame(1, $other->release_lock('job'));

        $leftovers = glob($this->tempDir . '/locks/*.lock');
        self::assertSame([], $leftovers === false ? [] : $leftovers);
    }

    private function seedUsers(): void
    {
        $this->db->insert('couch_users', ['name' => 'admin', 'password' => 'H1', 'email' => 'A@x.test', 'access_level' => 10]);
        $this->db->insert('couch_users', ['name' => 'bob', 'password' => 'H2', 'email' => 'b@x.test', 'access_level' => 2]);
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
            $path = $dir . '/' . $item;
            if (is_dir($path) && !is_link($path)) {
                $this->removeDirectory($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
