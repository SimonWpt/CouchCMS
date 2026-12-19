<?php

declare(strict_types=1);

namespace CouchCMS\Security;

use SensitiveParameter;

final class PasswordHasher
{
    public function hash(#[SensitiveParameter] string $password): string
    {
        return password_hash($password, PASSWORD_ARGON2ID);
    }

    /**
     * @param null|callable(string, string): bool $legacyVerifier
     */
    public function verify(
        #[SensitiveParameter]
        string $password,
        string $storedHash,
        ?callable $legacyVerifier = null,
    ): bool {
        if ($storedHash === '') {
            return false;
        }

        if (str_starts_with($storedHash, '$argon2') || str_starts_with($storedHash, '$2y$') || str_starts_with($storedHash, '$2b$')) {
            return password_verify($password, $storedHash);
        }

        if ($legacyVerifier !== null) {
            return $legacyVerifier($password, $storedHash);
        }

        return false;
    }

    public function needsRehash(string $storedHash): bool
    {
        if ($storedHash === '') {
            return true;
        }

        if (!str_starts_with($storedHash, '$argon2') && !str_starts_with($storedHash, '$2y$') && !str_starts_with($storedHash, '$2b$')) {
            return true;
        }

        return password_needs_rehash($storedHash, PASSWORD_ARGON2ID);
    }
}
