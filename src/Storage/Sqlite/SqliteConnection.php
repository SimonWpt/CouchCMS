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

        if ($this->databasePath !== ':memory:') {
            $dir = dirname($this->databasePath);
            if (!is_dir($dir) && !@mkdir($dir, 0o750, true)) {
                throw new RuntimeException('Unable to create SQLite storage directory.');
            }
        }

        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ];

        $pdo = new Sqlite('sqlite:' . $this->databasePath, null, null, $options);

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
     * @template T
     * @param callable(PDO): T $callback
     * @return T
     */
    public function transaction(callable $callback): mixed
    {
        $pdo = $this->pdo();
        $started = !$pdo->inTransaction();
        if ($started) {
            $pdo->exec('BEGIN IMMEDIATE');
        }

        try {
            $result = $callback($pdo);
            if ($started && $pdo->inTransaction()) {
                $pdo->exec('COMMIT');
            }

            return $result;
        } catch (Throwable $throwable) {
            if ($started && $pdo->inTransaction()) {
                $pdo->exec('ROLLBACK');
            }

            throw $throwable;
        }
    }
}
