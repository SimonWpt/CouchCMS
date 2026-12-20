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

    /**
     * Maps the raw level of a principal (a user). Unknown levels round DOWN so that a custom level never
     * grants more than the next lower built-in level. Do NOT use this for the level a resource requires:
     * see {@see self::forRequirement()}.
     */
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

    /**
     * Maps the raw level a resource (page, template, folder) requires. Unknown levels round UP so that the
     * mapped level is never less restrictive than the stored one (5 => Admin, not AuthenticatedSpecial).
     * Comparisons against a viewer should use the raw integer where it is available.
     */
    public static function forRequirement(int $level): self
    {
        return match (true) {
            $level <= self::Anonymous->value => self::Anonymous,
            $level <= self::Authenticated->value => self::Authenticated,
            $level <= self::AuthenticatedSpecial->value => self::AuthenticatedSpecial,
            $level <= self::Admin->value => self::Admin,
            default => self::SuperAdmin,
        };
    }

    public static function isKnown(int $level): bool
    {
        return self::tryFrom($level) instanceof self;
    }

    /**
     * Effective level required to view a page, mirroring legacy KWebpage::get_access_level() for a
     * page that is viewed or listed as such: a level set on the template or on the containing folder
     * (whichever is higher) is inherited and replaces the page's own level; otherwise the page's own
     * level applies.
     *
     * This holds for the default ("master") page of a clonable template as well. The legacy code only
     * ignores its level while the page object stands in for the template's list view, which is not a
     * record of the index - as a page it is listed by cms:pages under its own level like any other.
     */
    public static function effectiveRequirement(
        int $pageLevel,
        int $templateLevel,
        int $folderLevel = 0,
    ): int {
        if ($templateLevel !== 0 || $folderLevel !== 0) {
            return max($templateLevel, $folderLevel);
        }

        return $pageLevel;
    }

    public function allows(int $requiredLevel): bool
    {
        return $this->value >= $requiredLevel;
    }
}
