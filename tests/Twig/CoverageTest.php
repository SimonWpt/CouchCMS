<?php

declare(strict_types=1);

namespace CouchCMS\Tests\Twig;

use CouchCMS\Tests\Support\Corpus;
use CouchCMS\Tests\Support\TwigTestCase;

/**
 * No tag is forgotten: tests/Twig/corpus/coverage.php names every tag the site registers (core and all the
 * addons that ship with the fork), and says what stands for it in Twig.
 */
final class CoverageTest extends TwigTestCase
{
    public function testEveryRegisteredTagIsAccountedFor(): void
    {
        $decoded = json_decode(self::$site->get('tags.php')->body, true, 4, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        $registered = array_values(array_filter($decoded, is_string(...)));
        self::assertGreaterThan(200, count($registered));

        $coverage = require Corpus::DIR . '/coverage.php';
        self::assertIsArray($coverage);
        $named = array_map(strval(...), array_keys($coverage));

        self::assertSame([], array_values(array_diff($registered, $named)), 'Registered tags that the coverage list does not name');
        self::assertSame([], array_values(array_diff($named, $registered)), 'Tags in the coverage list that are not registered');

        foreach ($coverage as $tag => $entry) {
            self::assertIsArray($entry);
            [$kind, $what] = $entry;
            self::assertIsString($what);

            if ($kind === 'covered') {
                $file = dirname(Corpus::DIR) . '/' . $what;
                self::assertFileExists($file, $tag);
                // the tag is written in Twig there: {% tag … %} or tag(…), with the cms_ prefix where Twig has the name itself
                $prefix = in_array($tag, ['if', 'else', 'set', 'block', 'extends'], true) ? 'cms_' : '(?:cms_)?';
                $pattern = '~(\{%-?\s*' . $prefix . preg_quote((string) $tag, '~') . '\b|(?<![\w.|>$])' . $prefix . preg_quote((string) $tag, '~') . '\()~';
                self::assertMatchesRegularExpression($pattern, (string) file_get_contents($file), $tag . ' is not used in ' . $what);
            } elseif ($kind === 'same') {
                $target = $coverage[$what] ?? null;
                self::assertSame('covered', is_array($target) ? ($target[0] ?? null) : null, $tag . ' points to ' . $what . ', which is not covered itself');
            } else {
                self::assertSame('excluded', $kind, (string) $tag);
                self::assertGreaterThan(20, strlen($what), $tag . ' is excluded without a reason');
            }
        }
    }
}
