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

        // bin/couch install stores this value; couch/header.php compares it with K_COUCH_VERSION
        $header = (string) file_get_contents(dirname(__DIR__, 2) . '/couch/header.php');
        self::assertStringContainsString("define( 'K_COUCH_VERSION', '" . Version::LEGACY_SCHEMA_VERSION . "' )", $header);
        self::assertSame('8.5.0', Version::MIN_PHP_VERSION);
    }
}
