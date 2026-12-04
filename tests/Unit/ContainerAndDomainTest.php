<?php

declare(strict_types=1);

namespace CouchCMS\Tests\Unit;

use CouchCMS\Config\AppConfig;
use CouchCMS\Container\ServiceContainer;
use CouchCMS\Domain\AccessLevel;
use CouchCMS\Domain\FieldDefinition;
use CouchCMS\Domain\FieldType;
use CouchCMS\Domain\PageRecord;
use CouchCMS\Domain\PageStatus;
use CouchCMS\Domain\TemplateSchema;
use CouchCMS\Http\Request;
use CouchCMS\Http\Response;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use stdClass;

final class ContainerAndDomainTest extends TestCase
{
    public function testServiceContainerResolvesSingletonsAndDetectsCycles(): void
    {
        $container = new ServiceContainer();
        $container->set(stdClass::class, static fn(): stdClass => new stdClass());

        self::assertTrue($container->has(stdClass::class));
        self::assertFalse($container->has('missing.service'));

        $a = $container->getTyped(stdClass::class);
        $b = $container->getTyped(stdClass::class);
        self::assertSame($a, $b);

        $container->set('cycle_a', static fn(ServiceContainer $c): object => $c->get('cycle_b'));
        $container->set('cycle_b', static fn(ServiceContainer $c): object => $c->get('cycle_a'));

        $this->expectException(ContainerExceptionInterface::class);
        $container->get('cycle_a');
    }

    public function testServiceContainerThrowsNotFoundForMissingService(): void
    {
        $container = new ServiceContainer();

        $this->expectException(NotFoundExceptionInterface::class);
        $container->get('does.not.exist');
    }

    public function testAppConfigAndHttpRequestResponse(): void
    {
        $config = AppConfig::fromEnvironment(
            '/var/www/html',
            '/var/www/html/couch',
            'https://couchcms.ddev.site/',
            'test-secret',
        );

        self::assertSame('/var/www/html/content/', $config->contentDir);
        self::assertSame('/var/www/html/storage/database/couch.sqlite', $config->sqlitePath);

        $req = new Request(
            method: 'POST',
            path: '/blog/post',
            query: ['page' => '2'],
            post: ['title' => 'Hello'],
            cookies: ['sid' => 'abc'],
            headers: ['x-requested-with' => 'fetch'],
            server: ['REMOTE_ADDR' => '127.0.0.1'],
        );

        self::assertTrue($req->isPost());
        self::assertSame('2', $req->queryString('page'));
        self::assertSame('Hello', $req->postString('title'));
        self::assertSame('Hello', $req->inputString('title'));
        self::assertSame('fetch', $req->header('X-Requested-With'));
        self::assertSame('127.0.0.1', $req->clientIp());

        $resp = Response::json(['ok' => true], 201)->withHeader('X-Custom', "safe\r\n");
        self::assertSame(201, $resp->statusCode);
        self::assertSame('safe', $resp->headers['X-Custom']);
        self::assertSame('{"ok":true}', $resp->body);
    }

    public function testDomainDtosEnumsAndPropertyHooks(): void
    {
        self::assertTrue(AccessLevel::Admin->allows(AccessLevel::Authenticated->value));
        self::assertFalse(AccessLevel::Anonymous->allows(AccessLevel::Admin->value));

        $field = FieldDefinition::fromArray([
            'name' => 'body',
            'type' => 'richtext',
            'label' => 'Body Content',
            'required' => true,
        ]);
        self::assertSame('html', $field->storageExtension);
        self::assertSame(FieldType::Richtext, $field->type);

        $schema = TemplateSchema::fromArray([
            'name' => 'blog.php',
            'clonable' => true,
            'fields' => [$field->toArray()],
        ]);
        self::assertNotNull($schema->getField('body'));
        self::assertNull($schema->getField('unknown'));

        $page = PageRecord::fromArray([
            'id' => 10,
            'template' => 'blog.php',
            'slug' => 'first-post',
            'title' => 'First Post',
            'status' => 1,
            'access_level' => 0,
        ]);
        self::assertTrue($page->isPublished);
        self::assertSame(PageStatus::Published, $page->status);
        self::assertSame('first-post', $page->toArray()['slug']);
    }
}
