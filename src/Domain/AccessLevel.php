<?php

declare(strict_types=1);

namespace CouchCMS\Domain;

enum AccessLevel: int
{
    case Anonymous = 0;
    case Authenticated = 2;
    case AuthenticatedSpecial = 4;
    case Admin = 7;
    case SuperAdmin = 10;

    public static function fromRaw(int $level): self
    {
        return match (true) {
            $level >= self::SuperAdmin->value => self::SuperAdmin,
            $level >= self::Admin->value => self::Admin,
            $level >= self::AuthenticatedSpecial->value => self::AuthenticatedSpecial,
            $level >= self::Authenticated->value => self::Authenticated,
            default => self::Anonymous,
        };
    }

    public function allows(int $requiredLevel): bool
    {
        return $this->value >= $requiredLevel;
    }
}
