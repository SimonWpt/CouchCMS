<?php

declare(strict_types=1);

namespace CouchCMS\Storage\Sqlite;

use CouchCMS\Domain\AccessLevel;
use CouchCMS\Domain\UserRecord;
use NoDiscard;
use PDO;
use SensitiveParameter;

/**
 * Typed SQLite repositories for users, revocable sessions, settings, throttling, comments, folders, relations, and attachments.
 */
final readonly class SqliteRuntimeRepositories
{
    public function __construct(
        private SqliteConnection $connection,
    ) {}

    public function getSetting(string $key, ?string $default = null): ?string
    {
        $stmt = $this->connection->pdo()->prepare('SELECT v FROM settings WHERE k = :k');
        $stmt->execute([':k' => $key]);

        $val = $stmt->fetchColumn();

        return is_string($val) ? $val : $default;
    }

    public function setSetting(string $key, string $value): void
    {
        $this->connection->transaction(static function (PDO $pdo) use ($key, $value): void {
            $stmt = $pdo->prepare(<<<'SQL'
                INSERT INTO settings (k, v) VALUES (:k, :v)
                ON CONFLICT(k) DO UPDATE SET v = excluded.v
            SQL);
            $stmt->execute([':k' => $key, ':v' => $value]);
        });
    }

    public function createUser(
        string $name,
        string $title,
        string $email,
        #[SensitiveParameter]
        string $passwordHash,
        AccessLevel $accessLevel = AccessLevel::Authenticated,
        bool $disabled = false,
        bool $system = false,
    ): int {
        return $this->connection->transaction(static function (PDO $pdo) use ($name, $title, $email, $passwordHash, $accessLevel, $disabled, $system): int {
            $stmt = $pdo->prepare(<<<'SQL'
                INSERT INTO users (
                    name, title, password, email, access_level, disabled, registration_date, system
                ) VALUES (
                    :name, :title, :password, :email, :access_level, :disabled, :reg_date, :system
                )
            SQL);
            $stmt->execute([
                ':name' => $name,
                ':title' => $title,
                ':password' => $passwordHash,
                ':email' => $email,
                ':access_level' => $accessLevel->value,
                ':disabled' => $disabled ? 1 : 0,
                ':reg_date' => gmdate('Y-m-d H:i:s'),
                ':system' => $system ? 1 : 0,
            ]);

            return (int) $pdo->lastInsertId();
        });
    }

    #[NoDiscard]
    public function findUserByName(string $name): ?UserRecord
    {
        $stmt = $this->connection->pdo()->prepare('SELECT * FROM users WHERE name = :name');
        $stmt->execute([':name' => $name]);

        $row = $stmt->fetch();

        return is_array($row) ? $this->hydrateUser($row) : null;
    }

    public function issueSession(
        int $userId,
        string $rawToken,
        int $ttlSeconds,
        string $ipAddress = '',
        string $userAgent = '',
    ): void {
        $now = time();
        $tokenHash = hash('sha256', $rawToken);

        $this->connection->transaction(static function (PDO $pdo) use ($userId, $tokenHash, $now, $ttlSeconds, $ipAddress, $userAgent): void {
            $pdo->prepare('DELETE FROM sessions WHERE expires_at < :now')->execute([':now' => $now]);
            $stmt = $pdo->prepare(<<<'SQL'
                INSERT INTO sessions (user_id, token_hash, expires_at, created_at, ip_address, user_agent)
                VALUES (:uid, :thash, :exp, :created, :ip, :ua)
            SQL);
            $stmt->execute([
                ':uid' => $userId,
                ':thash' => $tokenHash,
                ':exp' => $now + max(60, $ttlSeconds),
                ':created' => $now,
                ':ip' => $ipAddress,
                ':ua' => mb_substr($userAgent, 0, 255),
            ]);
        });
    }

    #[NoDiscard]
    public function verifySessionUser(string $rawToken): ?UserRecord
    {
        $tokenHash = hash('sha256', $rawToken);
        $stmt = $this->connection->pdo()->prepare(<<<'SQL'
            SELECT u.*
            FROM sessions s
            INNER JOIN users u ON u.id = s.user_id
            WHERE s.token_hash = :thash AND s.expires_at >= :now AND u.disabled = 0
        SQL);
        $stmt->execute([':thash' => $tokenHash, ':now' => time()]);

        $row = $stmt->fetch();

        return is_array($row) ? $this->hydrateUser($row) : null;
    }

    public function revokeAllUserSessions(int $userId): void
    {
        $this->connection->transaction(static function (PDO $pdo) use ($userId): void {
            $pdo->prepare('DELETE FROM sessions WHERE user_id = :uid')->execute([':uid' => $userId]);
        });
    }

    /**
     * Atomically records a request/action attempt in throttle and enforces cooldown (used for login & comment flood).
     */
    #[NoDiscard]
    public function acquireActionWindow(string $ipAddress, string $action, int $cooldownSeconds): bool
    {
        $now = time();

        return $this->connection->transaction(static function (PDO $pdo) use ($ipAddress, $action, $cooldownSeconds, $now): bool {
            $stmt = $pdo->prepare('SELECT attempts, locked_until, updated_at FROM throttle WHERE ip_address = :ip AND action = :act');
            $stmt->execute([':ip' => $ipAddress, ':act' => $action]);

            $row = $stmt->fetch();

            if (is_array($row)) {
                $lockedUntil = is_numeric($row['locked_until'] ?? null) ? (int) $row['locked_until'] : 0;
                $updatedAt = is_numeric($row['updated_at'] ?? null) ? (int) $row['updated_at'] : 0;
                if ($lockedUntil > $now || ($cooldownSeconds > 0 && ($now - $updatedAt) < $cooldownSeconds)) {
                    return false;
                }
            }

            $upsert = $pdo->prepare(<<<'SQL'
                INSERT INTO throttle (ip_address, action, attempts, locked_until, updated_at)
                VALUES (:ip, :act, 1, 0, :now)
                ON CONFLICT(ip_address, action) DO UPDATE SET
                    attempts = throttle.attempts + 1,
                    updated_at = excluded.updated_at
            SQL);
            $upsert->execute([':ip' => $ipAddress, ':act' => $action, ':now' => $now]);

            return true;
        });
    }

    /**
     * @param list<int> $childIds
     */
    public function setRelations(int $parentPageId, string $fieldName, array $childIds): void
    {
        $this->connection->transaction(static function (PDO $pdo) use ($parentPageId, $fieldName, $childIds): void {
            $pdo->prepare('DELETE FROM relations WHERE pid = :pid AND fid = :fid')
                ->execute([':pid' => $parentPageId, ':fid' => $fieldName]);

            $insert = $pdo->prepare('INSERT INTO relations (pid, fid, cid, weight) VALUES (:pid, :fid, :cid, :weight)');
            $weight = 0;
            foreach ($childIds as $cid) {
                if (is_numeric($cid) && (int) $cid > 0) {
                    $insert->execute([
                        ':pid' => $parentPageId,
                        ':fid' => $fieldName,
                        ':cid' => (int) $cid,
                        ':weight' => ++$weight,
                    ]);
                }
            }
        });
    }

    /**
     * @return list<int>
     */
    #[NoDiscard]
    public function getRelatedChildIds(int $parentPageId, string $fieldName): array
    {
        $stmt = $this->connection->pdo()->prepare(
            'SELECT cid FROM relations WHERE pid = :pid AND fid = :fid ORDER BY weight ASC',
        );
        $stmt->execute([':pid' => $parentPageId, ':fid' => $fieldName]);

        $ids = [];
        while (($col = $stmt->fetchColumn()) !== false) {
            if (is_numeric($col)) {
                $ids[] = (int) $col;
            }
        }

        return $ids;
    }

    public function recordAttachmentHit(string $diskName): int
    {
        return $this->connection->transaction(static function (PDO $pdo) use ($diskName): int {
            $pdo->prepare('UPDATE attachments SET hit_count = hit_count + 1 WHERE file_disk_name = :d')
                ->execute([':d' => $diskName]);
            $stmt = $pdo->prepare('SELECT hit_count FROM attachments WHERE file_disk_name = :d');
            $stmt->execute([':d' => $diskName]);

            $val = $stmt->fetchColumn();

            return is_numeric($val) ? (int) $val : 0;
        });
    }

    /**
     * @param array<mixed> $row
     */
    private function hydrateUser(array $row): UserRecord
    {
        return new UserRecord(
            id: is_numeric($row['id'] ?? null) ? (int) $row['id'] : 0,
            name: is_string($row['name'] ?? null) ? $row['name'] : '',
            title: is_string($row['title'] ?? null) ? $row['title'] : '',
            email: is_string($row['email'] ?? null) ? $row['email'] : '',
            passwordHash: is_string($row['password'] ?? null) ? $row['password'] : '',
            accessLevel: AccessLevel::fromRaw(is_numeric($row['access_level'] ?? null) ? (int) $row['access_level'] : 0),
            disabled: (bool) ($row['disabled'] ?? 0),
            system: (bool) ($row['system'] ?? 0),
            activationKey: is_string($row['activation_key'] ?? null) ? $row['activation_key'] : '',
            passwordResetKey: is_string($row['password_reset_key'] ?? null) ? $row['password_reset_key'] : '',
            failedLogins: is_numeric($row['failed_logins'] ?? null) ? (int) $row['failed_logins'] : 0,
            lastFailed: is_numeric($row['last_failed'] ?? null) ? (int) $row['last_failed'] : 0,
            registrationDate: is_string($row['registration_date'] ?? null) ? $row['registration_date'] : null,
        );
    }
}
