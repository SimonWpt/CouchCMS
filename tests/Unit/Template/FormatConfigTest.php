<?php

declare(strict_types=1);

namespace CouchCMS\Tests\Unit\Template;

use CouchCMS\Template\Twig\FormatConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FormatConfigTest extends TestCase
{
    /** @return array<array-key, mixed> */
    private static function settings(string $json): array
    {
        $settings = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        self::assertIsArray($settings);

        return $settings;
    }

    public function testANewConfiguration(): void
    {
        $settings = self::settings(FormatConfig::build(null, ['pages', 'cms_pages'], []));

        self::assertSame('nunjucks', $settings['profile']);
        self::assertSame('twig', $settings['extension']);
        self::assertSame('cms_pages,pages', $settings['custom_blocks']);
        self::assertTrue($settings['no_function_formatting']);
        self::assertArrayNotHasKey('indent', $settings);
        self::assertArrayNotHasKey('extend_exclude', $settings);
        self::assertSame(2, self::settings(FormatConfig::build(null, [], [], 2))['indent']);
    }

    public function testASecondRunChangesNothing(): void
    {
        $first = FormatConfig::build(null, ['pages', 'each'], ['couch/snippets/b.twig', 'couch/snippets/a.twig'], 2);

        self::assertSame($first, FormatConfig::build($first, ['each', 'pages'], ['couch/snippets/a.twig', 'couch/snippets/b.twig']));
    }

    public function testOtherSettingsAreKeptAndTheListsBroughtUpToDate(): void
    {
        $present = <<<'JSON'
            {
                "max_line_length": 100,
                "quote_style": "double",
                "js": {},
                "custom_blocks": ["mine", "pages"],
                "extend_exclude": ["old/[a,b]{1,2}\\.twig", "couch/snippets/gone\\.twig$ # djlint:off"]
            }
            JSON;
        $built = FormatConfig::build($present, ['pages', 'each'], ['couch/snippets/new.twig']);
        $settings = self::settings($built);

        self::assertSame(100, $settings['max_line_length']);
        self::assertSame('double', $settings['quote_style']);
        self::assertStringContainsString('"js": {}', $built);
        self::assertSame('each,mine,pages', $settings['custom_blocks']);
        self::assertSame(['old/[a,b]{1,2}\.twig', 'couch/snippets/new\.twig$ # djlint:off'], $settings['extend_exclude']);

        // the same list written as one text
        $settings = self::settings(FormatConfig::build('{"extend_exclude": "old/[a,b]{1,2}\\\\.twig, tmp"}', [], []));
        self::assertSame(['old/[a,b]{1,2}\.twig', 'tmp'], $settings['extend_exclude']);
    }

    public function testAFileNameIsNotAPattern(): void
    {
        $settings = self::settings(FormatConfig::build(null, [], ['couch/snippets/a b#1 (ü).twig']));

        self::assertSame(['couch/snippets/a\ b\#1\ \(ü\)\.twig$ # djlint:off'], $settings['extend_exclude']);
    }

    /** @return iterable<string, array{string}> */
    public static function broken(): iterable
    {
        yield 'not JSON' => ['{"indent": 4,}'];
        yield 'a list' => ['[1]'];
        yield 'a text' => ['"x"'];
    }

    #[DataProvider('broken')]
    public function testAFileThatIsNotUnderstoodIsRefused(string $present): void
    {
        $this->expectException(\JsonException::class);
        FormatConfig::build($present, [], []);
    }

    public function testWhichFilesAreMarked(): void
    {
        self::assertTrue(FormatConfig::isOff("{# djlint:off #}\nx"));
        self::assertTrue(FormatConfig::isOff("\u{FEFF}{# djlint:off #}\r\nx"));
        self::assertFalse(FormatConfig::isOff("x\n{# djlint:off #}\nx"));
        self::assertFalse(FormatConfig::isOff("{# djlint:off #}\nx\n{# djlint:on #}\ny"), 'only a part of the file');
        self::assertFalse(FormatConfig::isOff("{# djlint:off #}{% send_mail %}\nx"));
    }
}
