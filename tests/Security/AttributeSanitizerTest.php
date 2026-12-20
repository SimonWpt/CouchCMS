<?php

declare(strict_types=1);

namespace CouchCMS\Tests\Security;

use CouchCMS\Security\AttributeSanitizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AttributeSanitizerTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function attributes(): iterable
    {
        // what editors write and must survive
        yield 'link' => ['a', 'href="https://example.com/a?b=1&amp;c=2" target="_blank" rel="noopener noreferrer"', 'href="https://example.com/a?b=1&amp;c=2" target="_blank" rel="noopener noreferrer"'];
        yield 'relative link' => ['a', 'href="/news/first.html#top"', 'href="/news/first.html#top"'];
        yield 'mail link' => ['a', 'href="mailto:info@example.com"', 'href="mailto:info@example.com"'];
        yield 'anchor' => ['a', 'id="top" name="top"', 'id="top" name="top"'];
        yield 'image' => ['img', 'src="/couch/uploads/image/a.png" alt="A &amp; B" width="100"', 'src="/couch/uploads/image/a.png" alt="A &amp; B" width="100"'];
        yield 'quill list item' => ['li', 'data-list="bullet" class="ql-indent-1"', 'data-list="bullet" class="ql-indent-1"'];
        yield 'quill code block' => ['pre', 'class="ql-syntax" spellcheck="false"', 'class="ql-syntax" spellcheck="false"'];
        yield 'table cell' => ['td', 'colspan="2" style="vertical-align:top"', 'colspan="2" style="vertical-align: top"'];
        yield 'colours' => ['span', 'style="color: rgb(230, 0, 0); background-color: #ff0"', 'style="color: rgb(230, 0, 0); background-color: #ff0"'];
        yield 'font family' => ['span', "style=\"font-family: 'Times New Roman', serif\"", 'style="font-family: &#039;Times New Roman&#039;, serif"'];
        yield 'word containing script' => ['p', 'title="description of javascript"', 'title="description of javascript"'];
        yield 'unquoted and single-quoted values' => ['a', "href=/a title='say \"hi\"'", 'href="/a" title="say &quot;hi&quot;"'];
        yield 'attribute without a value' => ['details', 'open', 'open=""'];

        // event handlers, whether the old word list knew them or not
        yield 'onerror' => ['img', 'src=x onerror=alert(1)', 'src="x"'];
        yield 'onbeforetoggle' => ['details', 'open onbeforetoggle=alert(1)', 'open=""'];
        yield 'oncontentvisibilityautostatechange' => ['div', 'style="content-visibility:auto" oncontentvisibilityautostatechange=alert(1)', ''];
        yield 'handler in upper case' => ['p', 'ONCLICK="alert(1)" Title="x"', 'title="x"'];
        yield 'handler glued to a value' => ['p', 'title="x"onclick="alert(1)"', 'title="x"'];
        yield 'handler behind a slash' => ['p', 'title="x"/onclick="alert(1)"', 'title="x"'];

        // a value must not be able to close the tag
        yield 'encoded tag break-out' => ['div', 'title="&quot;&gt;&lt;iframe src=//evil.example&gt;"', 'title="&quot;&gt;&lt;iframe src=//evil.example&gt;"'];
        yield 'numeric entities' => ['div', 'title="&#34;&#x3e;&#60;base href=//evil.example/&#62;"', 'title="&quot;&gt;&lt;base href=//evil.example/&gt;"'];
        yield 'double encoded stays text' => ['div', 'title="&amp;quot;&amp;gt;"', 'title="&amp;quot;&amp;gt;"'];

        // URLs
        yield 'javascript url' => ['a', 'href="javascript:alert(1)" title="t"', 'title="t"'];
        yield 'javascript url with entities' => ['a', 'href="&#x6A;avascript&colon;alert(1)"', ''];
        yield 'javascript url with a tab and a line break' => ['a', "href=\" \tjava\nscript:alert(1)\"", ''];
        yield 'javascript url in mixed case' => ['a', 'href="JaVaScRiPt:alert(1)"', ''];
        yield 'javascript url behind a no-break space' => ['a', "href=\"\u{A0}javascript:alert(1)\"", ''];
        yield 'data url' => ['img', 'src="data:image/svg+xml,&lt;svg onload=alert(1)&gt;"', ''];
        yield 'vbscript url' => ['a', 'href="vbscript:msgbox(1)"', ''];
        yield 'colon in the path is no scheme' => ['a', 'href="/wiki/Help:Contents"', 'href="/wiki/Help:Contents"'];
        yield 'colon in the query is no scheme' => ['a', 'href="search.php?q=a:b"', 'href="search.php?q=a:b"'];

        // styles
        yield 'overlay' => ['p', 'style="position:fixed;top:0;left:0;z-index:9;width:100%;color:red"', 'style="width: 100%; color: red"'];
        yield 'url in a style' => ['b', 'style="color:red;background:url(//evil.example/x)"', 'style="color: red"'];
        yield 'expression in a style' => ['b', 'style="width:expression(alert(1))"', ''];
        yield 'escape in a style' => ['b', 'style="color:\72 ed"', ''];
        yield 'comment in a style' => ['b', 'style="color:red/**/"', ''];
        yield 'unquoted style' => ['b', 'style=color:red;position:fixed', 'style="color: red"'];

        // everything that is not on the list
        yield 'unknown attributes' => ['div', 'contenteditable tabindex="1" data-toggle="modal" srcdoc="x" formaction="/x"', ''];
        yield 'attribute of another element' => ['p', 'href="/a" src="/b"', ''];
        yield 'first attribute of a name wins' => ['a', 'href="/a" href="javascript:alert(1)"', 'href="/a"'];
        yield 'nothing at all' => ['p', '   ', ''];
    }

    #[DataProvider('attributes')]
    public function testKeepsHarmlessAttributesOnly(string $tag, string $raw, string $expected): void
    {
        self::assertSame($expected, (new AttributeSanitizer())->sanitize($tag, $raw));
    }

    public function testResultIsStable(): void
    {
        $sanitizer = new AttributeSanitizer();
        foreach (self::attributes() as [$tag, $raw]) {
            $once = $sanitizer->sanitize($tag, $raw);
            self::assertSame($once, $sanitizer->sanitize($tag, $once), $raw);
        }
    }

    public function testTagNameIsCaseInsensitive(): void
    {
        self::assertSame('href="/a"', (new AttributeSanitizer())->sanitize('A', 'HREF="/a"'));
    }
}
