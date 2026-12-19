<?php

declare(strict_types=1);

namespace CouchCMS\Storage\Sqlite;

use PDO;
use Pdo\Sqlite;
use RuntimeException;
use Throwable;

final class SqliteConnection
{
    private ?PDO $pdo = null;

    private int $savepointDepth = 0;

    public function __construct(
        private readonly string $databasePath,
    ) {}

    public function databasePath(): string
    {
        return $this->databasePath;
    }

    public function pdo(): PDO
    {
        if ($this->pdo instanceof PDO) {
            return $this->pdo;
        }

        $isNewFile = false;
        if ($this->databasePath !== ':memory:') {
            // Modes are requested group-writable and narrowed by the process umask, so that a CLI user and the
            // web server user can share the storage through a common group (umask 007 / 002).
            $dir = dirname($this->databasePath);
            if (!is_dir($dir) && !@mkdir($dir, 0o770, true) && !is_dir($dir)) {
                throw new RuntimeException('Unable to create SQLite storage directory.');
            }
            clearstatcache(true, $this->databasePath);
            $isNewFile = !file_exists($this->databasePath);
        }

        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ];

        $pdo = new Sqlite('sqlite:' . $this->databasePath, null, null, $options);

        if ($isNewFile) {
            // SQLite derives the mode of the -wal/-shm/-journal files from the main database file.
            @chmod($this->databasePath, 0o660 & ~umask());
        }

        $pdo->exec('PRAGMA busy_timeout = 5000');
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('PRAGMA temp_store = MEMORY');
        if ($this->databasePath !== ':memory:') {
            $pdo->exec('PRAGMA journal_mode = WAL');
            $pdo->exec('PRAGMA synchronous = NORMAL');
        }

        $this->pdo = $pdo;

        return $pdo;
    }

    /**
     * Executes $callback inside an atomic SQLite IMMEDIATE write transaction.
     *
     * When a transaction is already open on this connection (e.g. the legacy page-save transaction) the
     * callback runs inside a SAVEPOINT instead, so a failure undoes only the callback's own writes and
     * leaves the surrounding transaction usable.
     *
     * @template T
     * @param callable(PDO): T $callback
     * @return T
     */
    public function transaction(callable $callback): mixed
    {
        $pdo = $this->pdo();

        return $pdo->inTransaction()
            ? $this->savepoint($pdo, $callback)
            : $this->immediate($pdo, $callback);
    }

    /**
     * @template T
     * @param callable(PDO): T $callback
     * @return T
     */
    private function immediate(PDO $pdo, callable $callback): mixed
    {
        $pdo->exec('BEGIN IMMEDIATE');

        try {
            $result = $callback($pdo);
            if ($pdo->inTransaction()) {
                $pdo->exec('COMMIT');
            }

            return $result;
        } catch (Throwable $throwable) {
            if ($pdo->inTransaction()) {
                $pdo->exec('ROLLBACK');
            }

            throw $throwable;
        }
    }

    /**
     * @template T
     * @param callable(PDO): T $callback
     * @return T
     */
    private function savepoint(PDO $pdo, callable $callback): mixed
    {
        $name = 'cms_tx_' . $this->savepointDepth;
        $pdo->exec('SAVEPOINT ' . $name);
        ++$this->savepointDepth;

        try {
            $result = $callback($pdo);
            if ($pdo->inTransaction()) {
                $pdo->exec('RELEASE SAVEPOINT ' . $name);
            }

            return $result;
        } catch (Throwable $throwable) {
            if ($pdo->inTransaction()) {
                try {
                    $pdo->exec('ROLLBACK TO SAVEPOINT ' . $name);
                    $pdo->exec('RELEASE SAVEPOINT ' . $name);
                } catch (Throwable) {
                    // the surrounding transaction was already rolled back as a whole (e.g. SQLITE_FULL)
                }
            }

            throw $throwable;
        } finally {
            --$this->savepointDepth;
        }
    }
}
