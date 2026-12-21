<?php

declare(strict_types=1);

namespace CouchCMS\Tests\Twig;

use CouchCMS\Tests\Support\TwigTestCase;

/** `bin/couch template:lint`: mistakes in Twig files, found without rendering a page. */
final class LintTest extends TwigTestCase
{
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        self::$site->write('couch/snippets/lint/clean.twig', <<<'TPL'
            {% pages masterpage='news.php' limit=3 %}
              <a href="{{ k_page_link }}">{{ k_page_title }}</a> {{ shout(k_page_name) }}
              {% show_repeatable 'images' %}{{ title }}{% endshow_repeatable %}
              {{ input(type='text', name='q', ...{'data-id': k_page_id}) }}
            {% endpages %}
            TPL);
    }

    public function testACleanFileHasNoFindings(): void
    {
        $result = self::$site->cli(['template:lint', 'lint/clean.twig']);

        self::assertSame(0, $result['code'], $result['out'] . $result['err']);
        self::assertStringContainsString('1 file(s) checked, no findings.', $result['out']);
    }

    public function testFindingsNameFileLineAndWhatToDo(): void
    {
        self::$site->write('couch/snippets/lint/bad/syntax.twig', "ok\n{{ k_page_title | }}");
        self::$site->write('couch/snippets/lint/bad/unknown-tag.twig', "\n\n{% no_such_tag %}x{% endno_such_tag %}");
        self::$site->write('couch/snippets/lint/bad/unknown-function.twig', "{{ no_such_function() }}");
        self::$site->write('couch/snippets/lint/bad/not-closed.twig', "a\n{% pages masterpage='news.php' %}\n<li>{{ k_page_title }}</li>\n");
        self::$site->write('couch/snippets/lint/bad/end-without-start.twig', "{{ editable(name='x', type='text') }}{% endeditable %}");
        self::$site->write('couch/snippets/lint/bad/hyphen.twig', "\n{{ input(type='text', data-id='5') }}");

        $result = self::$site->cli(['template:lint', 'lint/bad']);
        $out = $result['out'];

        self::assertSame(1, $result['code'], $out . $result['err']);
        self::assertMatchesRegularExpression('~^lint/bad/syntax\.twig:2: Unexpected token~m', $out);
        self::assertMatchesRegularExpression('~^lint/bad/unknown-tag\.twig:3: Unknown "no_such_tag" tag~m', $out);
        self::assertMatchesRegularExpression('~^lint/bad/unknown-function\.twig:1: Unknown "no_such_function" function~m', $out);
        self::assertMatchesRegularExpression('~^lint/bad/not-closed\.twig:2: "pages" is not closed: \{% endpages %\} is missing~m', $out);
        self::assertMatchesRegularExpression('~^lint/bad/end-without-start\.twig:1: Unknown "endeditable" tag~m', $out);
        self::assertStringContainsString('A Couch tag without content has no end tag', $out);
        self::assertMatchesRegularExpression('~^lint/bad/hyphen\.twig:2: Cannot assign~m', $out);
        self::assertStringContainsString("goes into a hash: ...{'data-id': 5}", $out);
        self::assertStringNotContainsString('lint/clean.twig', $out);
        self::assertStringContainsString('6 file(s) checked, 6 finding(s).', $out);

        // without arguments: every .twig file of the snippets folder
        $all = self::$site->cli(['template:lint']);
        self::assertSame(1, $all['code']);
        self::assertStringContainsString('lint/bad/syntax.twig:2:', $all['out']);
        self::assertMatchesRegularExpression('~^\d{2,} file\(s\) checked, \d+ finding\(s\)\.$~m', $all['out']);

        // nothing was rendered or compiled on the way
        self::assertSame([], self::$site->phpErrors());
    }

    public function testFilesCanBeGivenAsPaths(): void
    {
        self::$site->write('couch/snippets/lint/one/broken.twig', '{% if %}');

        $byPath = self::$site->cli(['template:lint', self::$site->dir . '/couch/snippets/lint/one/broken.twig']);
        self::assertSame(1, $byPath['code'], $byPath['out'] . $byPath['err']);
        self::assertStringContainsString('lint/one/broken.twig:1:', $byPath['out']);

        $relative = self::$site->cli(['template:lint', 'broken.twig', '../clean.twig'], self::$site->dir . '/couch/snippets/lint/one');
        self::assertSame(1, $relative['code'], $relative['out'] . $relative['err']);
        self::assertStringContainsString('2 file(s) checked, 1 finding(s).', $relative['out']);

        $outside = self::$site->cli(['template:lint', self::$site->dir . '/couch/config.php']);
        self::assertSame(2, $outside['code']);
        self::assertStringContainsString('is not a file or folder of the snippets folder', $outside['out'] . $outside['err']);
    }
}
