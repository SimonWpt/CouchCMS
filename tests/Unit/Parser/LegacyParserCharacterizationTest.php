<?php

declare(strict_types=1);

namespace CouchCMS\Tests\Unit\Parser;

use KContext;
use KParser;
use PHPUnit\Framework\TestCase;

final class LegacyParserCharacterizationTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        if (!defined('K_COUCH_DIR')) {
            define('K_COUCH_DIR', dirname(__DIR__, 3) . '/couch/');
        }

        require_once K_COUCH_DIR . 'parser/parser.php';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $GLOBALS['FUNCS'] = new class {
            /**
             * @param array<int, mixed> $args
             */
            public function dispatch_event(string $event, array $args = []): bool
            {
                return false;
            }

            public function json_encode(mixed $value): string
            {
                return (string) json_encode($value);
            }

            public function json_decode(string $json): mixed
            {
                return json_decode($json, true);
            }
        };
    }

    public function testParsesTextAndSelfClosingTag(): void
    {
        $template = 'Hello <cms:show "world" />!';
        $parser = new KParser($template);
        $dom = $parser->get_DOM();

        self::assertSame(K_NODE_TYPE_ROOT, $dom->type);
        self::assertCount(3, $dom->children);
        self::assertSame(K_NODE_TYPE_TEXT, $dom->children[0]->type);
        self::assertSame('Hello ', $dom->children[0]->text);

        self::assertSame(K_NODE_TYPE_CODE, $dom->children[1]->type);
        self::assertSame('show', $dom->children[1]->name);
        self::assertSame('world', $dom->children[1]->attributes[0]['value']);

        self::assertSame(K_NODE_TYPE_TEXT, $dom->children[2]->type);
        self::assertSame('!', $dom->children[2]->text);
    }

    public function testLineNumbersCountTheLineBreakBehindATag(): void
    {
        // the parser drops the line break that follows a tag; it is a line all the same
        $template = "<cms:a />\n<cms:b>\n<cms:c />\n</cms:b>\n<cms:d x=\"<cms:e />\n<cms:f />\" />";
        $parser = new KParser($template, 1);
        $dom = $parser->get_DOM();

        $lines = [];
        $walk = static function (\KNode $node) use (&$walk, &$lines): void {
            foreach ($node->children as $child) {
                if ($child->type !== K_NODE_TYPE_CODE) {
                    continue;
                }
                $lines[$child->name] = $child->line_num;
                foreach ($child->attributes as $attribute) {
                    if ($attribute['value'] instanceof \KNode) {
                        $walk($attribute['value']);
                    }
                }
                $walk($child);
            }
        };
        $walk($dom);

        self::assertSame(['a' => 1, 'b' => 2, 'c' => 3, 'd' => 6, 'e' => 5, 'f' => 6], $lines); // (a tag counts where it ends)
    }

    public function testParsesNestedPagesAndConditionalTags(): void
    {
        $template = '<cms:pages masterpage="blog.php"><cms:if k_page_title == "Hi"><b><cms:show k_page_title /></b></cms:if></cms:pages>';
        $parser = new KParser($template);
        $dom = $parser->get_DOM();

        self::assertCount(3, $dom->children);
        self::assertSame(K_NODE_TYPE_TEXT, $dom->children[0]->type);
        self::assertSame('', $dom->children[0]->text);
        $pagesNode = $dom->children[1];
        self::assertSame('pages', $pagesNode->name);
        self::assertSame('masterpage', $pagesNode->attributes[0]['name']);
        self::assertSame('=', $pagesNode->attributes[0]['op']);
        self::assertSame('blog.php', $pagesNode->attributes[0]['value']);

        self::assertCount(3, $pagesNode->children);
        $ifNode = $pagesNode->children[1];
        self::assertSame('if', $ifNode->name);
        self::assertSame('k_page_title', $ifNode->attributes[0]['name']);
        self::assertSame('==', $ifNode->attributes[0]['op']);
        self::assertSame('Hi', $ifNode->attributes[0]['value']);
        self::assertSame(K_VAL_TYPE_LITERAL, $ifNode->attributes[0]['value_type']);
    }

    public function testContextScopingAndDotNotation(): void
    {
        $ctx = new KContext();
        $ctx->push('__ROOT__');
        $ctx->set('site', 'CouchCMS', 'global');
        $ctx->set('user', ['name' => 'Alice'], 'global');

        self::assertSame('CouchCMS', $ctx->get('site'));
        self::assertSame('Alice', $ctx->get('user.name'));

        $ctx->push('pages');
        $ctx->set('title', 'Nested');
        self::assertSame('Nested', $ctx->get('title'));
        self::assertSame('Alice', $ctx->get('user.name'));

        $ctx->pop();
        self::assertNull($ctx->get('title'));
    }
}
