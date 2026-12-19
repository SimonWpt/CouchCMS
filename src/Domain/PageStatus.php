<?php

declare(strict_types=1);

namespace CouchCMS\Domain;

enum PageStatus: string
{
    case Published = 'published';
    case Draft = 'draft';
    case Pending = 'pending';

    public static function fromLegacyCode(int $status): self
    {
        return match ($status) {
            1 => self::Published,
            0 => self::Draft,
            default => self::Pending,
        };
    }

    /**
     * Resolves legacy CouchCMS page status where publish_date determines published vs draft.
     */
    public static function fromLegacyPage(int $status, ?string $publishDate): self
    {
        if (in_array($publishDate, [null, '', '0000-00-00 00:00:00'], true)) {
            return self::Draft;
        }
        if ($status === 2) {
            return self::Pending;
        }

        return self::Published;
    }

    public function toLegacyCode(): int
    {
        return match ($this) {
            self::Published => 1,
            self::Draft => 0,
            self::Pending => 2,
        };
    }
}
