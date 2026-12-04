<?php

declare(strict_types=1);

namespace CouchCMS\Tests\Unit;

use CouchCMS\Version;
use PHPUnit\Framework\TestCase;

final class VersionTest extends TestCase
{
    public function testVersionConstantsAreDefined(): void
    {
        self::assertSame('3.0.0-dev', Version::COUCH_VERSION);
        self::assertSame('8.5.0', Version::MIN_PHP_VERSION);
    }
}
