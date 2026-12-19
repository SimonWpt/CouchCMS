<?php

declare(strict_types=1);

namespace CouchCMS\Tests\Unit\Routing;

use PHPUnit\Framework\TestCase;
use Route;

final class LegacyRouteTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once dirname(__DIR__, 3) . '/couch/route.php';
    }

    public function testMatchesParameterizedRouteAndGeneratesPath(): void
    {
        $route = new Route(
            name: 'article',
            masterpage: 'blog.php',
            path: '/blog/{:slug}/{:id}',
            params: ['id' => '(\d+)'],
        );

        $server = ['REQUEST_METHOD' => 'GET', 'HTTPS' => 'off'];
        self::assertTrue($route->isMatch('/blog/hello-world/42', $server));
        self::assertSame('hello-world', $route->values['slug']);
        self::assertSame('42', $route->values['id']);

        self::assertFalse($route->isMatch('/blog/hello-world/abc', $server));
        self::assertSame('/blog/test-post/7', $route->generate(['slug' => 'test-post', 'id' => 7]));
    }
}
