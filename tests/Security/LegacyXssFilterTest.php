<?php

declare(strict_types=1);

namespace CouchCMS\Tests\Security;

use KHTMLParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The filter behind `$FUNCS->cleanXSS()`: query string values (`cms:gpc`), front-end form
 * input, comments and the regions saved in the admin panel all pass through it
 * (upstream issue #95).
 */
final class LegacyXssFilterTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        if (!defined('K_COUCH_DIR')) {
            define('K_COUCH_DIR', dirname(__DIR__, 2) . '/couch/');
        }
        if (!defined('K_CHARSET')) {
            define('K_CHARSET', 'utf-8');
        }
        if (!defined('K_HTML4_SELFCLOSING_TAGS')) {
            define('K_HTML4_SELFCLOSING_TAGS', 0);
        }

        require_once K_COUCH_DIR . 'parser/parser.php';
        require_once K_COUCH_DIR . 'parser/HTMLParser.php';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $GLOBALS['FUNCS'] = new class {
            public function escape_HTML(mixed $str): string
            {
                return (string) preg_replace('/&amp;(#[0-9]+|[a-z]+);/i', '&$1;', htmlspecialchars(is_scalar($str) ? (string) $str : '', ENT_QUOTES, 'UTF-8'));
            }
        };
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function markup(): iterable
    {
        yield 'script tag is shown as text' => [
            '<script>alert(1)</script>',
            '&lt;script&gt;alert(1)&lt;/script&gt;',
        ];
        yield 'iframe is shown as text' => [
            '<iframe src="//evil.example"></iframe>',
            '&lt;iframe src=&quot;//evil.example&quot;&gt;&lt;/iframe&gt;',
        ];
        yield 'known event handler' => [
            '<img src=x onerror=alert(1)>',
            '<img src="x"/>',
        ];
        yield 'event handler the word list did not know' => [
            '<div style="content-visibility:auto" oncontentvisibilityautostatechange=alert(1)>x</div>',
            '<div>x</div>',
        ];
        yield 'another one' => [
            '<details open onbeforetoggle=alert(1)>x</details>',
            '<details open="">x</details>',
        ];
        yield 'encoded value closing the tag' => [
            '<div title="&quot;&gt;&lt;iframe src=//evil.example&gt;">x</div>',
            '<div title="&quot;&gt;&lt;iframe src=//evil.example&gt;">x</div>',
        ];
        yield 'encoded value opening a base tag' => [
            '<p title="&#34;&#62;&#60;base href=//evil.example/&#62;">x</p>',
            '<p title="&quot;&gt;&lt;base href=//evil.example/&gt;">x</p>',
        ];
        yield 'javascript link' => [
            '<a href="java&#9;script:alert(1)">x</a>',
            '<a>x</a>',
        ];
        yield 'overlay' => [
            '<p style="position:fixed;top:0;left:0;width:100%;height:100%">Login expired</p>',
            '<p style="width: 100%; height: 100%">Login expired</p>',
        ];
        yield 'formatting of an editor is kept' => [
            '<p class="ql-align-center">A <span style="color: rgb(230, 0, 0)">red</span> <a href="/a?b=1&amp;c=2" target="_blank">link</a></p><ol><li data-list="bullet">one</li></ol>',
            '<p class="ql-align-center">A <span style="color: rgb(230, 0, 0)">red</span> <a href="/a?b=1&amp;c=2" target="_blank">link</a></p><ol><li data-list="bullet">one</li></ol>',
        ];
        yield 'words are no longer mangled' => [
            '<p title="description">a script in javascript</p>',
            '<p title="description">a script in javascript</p>',
        ];
        yield 'plain text is escaped' => [
            'a < b & "c"',
            'a &lt; b &amp; &quot;c&quot;',
        ];
    }

    #[DataProvider('markup')]
    public function testVisitorMarkupIsDefused(string $input, string $expected): void
    {
        self::assertSame($expected, (new KHTMLParser($input, '', 1))->get_HTML());
    }

    public function testOutputNeverCarriesAnEventHandlerOrAForeignTag(): void
    {
        $payloads = [
            '<img src=x onerror=alert(1)>',
            '<p onbeforematch=alert(1) hidden=until-found>x</p>',
            '<a href=# onclose=alert(1)>x</a>',
            '<div onbeforeinput=alert(1) contenteditable>x</div>',
            '<div title="&quot; onmouseover=&quot;alert(1)">x</div>',
            '<div title="&quot;&gt;&lt;meta http-equiv=refresh content=0;url=//evil.example&gt;">x</div>',
            '<div title="&quot;&gt;&lt;form action=//evil.example&gt;&lt;input name=pw&gt;">x</div>',
            "<div title='&apos;&gt;&lt;script&gt;alert(1)&lt;/script&gt;'>x</div>",
        ];

        foreach ($payloads as $payload) {
            $html = (new KHTMLParser($payload, '', 1))->get_HTML();

            // what is left of the markup once the quoted attribute values are taken out
            $outsideValues = (string) preg_replace('/="[^"]*"/', '', $html);
            self::assertDoesNotMatchRegularExpression('/\bon[a-z]+\s*=/i', $outsideValues, $payload);
            self::assertDoesNotMatchRegularExpression('/<\s*(?:iframe|base|meta|form|input|script)\b/i', $html, $payload);
        }
    }

    public function testCommentsKeepTheLinkTargetOnly(): void
    {
        $html = (new KHTMLParser('<a href="https://example.com/" class="x" style="color:red">x</a> <b class="y">y</b>', '', 1, 1))->get_HTML();

        self::assertSame('<a rel="external nofollow" href="https://example.com/">x</a> <b>y</b>', $html);
    }

    public function testWithNoTagAllowedEverythingIsText(): void
    {
        // the way the query string is treated
        $html = (new KHTMLParser('<b>bold</b> <a href="https://evil.example/">click</a> <img src="//evil.example/x.gif"> & text', '', 1, 0, 'none'))->get_HTML();

        self::assertStringNotContainsString('<', $html);
        self::assertStringNotContainsString('>', $html);
        self::assertStringStartsWith('&lt;b&gt;bold&lt;/b&gt; &lt;a href=&quot;https://evil.example/&quot;&gt;click&lt;/a&gt;', $html);
        self::assertStringEndsWith(' &amp; text', $html);
    }

    public function testTagsOutsideTheAllowedOnesAreShownAsText(): void
    {
        $html = (new KHTMLParser('<b onclick="x()">b</b><i>i</i>', '', 1, 0, 'i'))->get_HTML();

        self::assertSame('&lt;b onxxxclick=&quot;x()&quot;&gt;b&lt;/b&gt;<i>i</i>', $html);
    }
}
