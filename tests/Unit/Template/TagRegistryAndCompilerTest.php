<?php

declare(strict_types=1);

namespace CouchCMS\Tests\Unit\Template;

use CouchCMS\Template\AsEventListener;
use CouchCMS\Template\AsTag;
use CouchCMS\Template\TagRegistry;
use CouchCMS\Template\TemplateCompiler;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class TagRegistryAndCompilerTest extends TestCase
{
    public function testDiscoversAttributeBasedTagsAndListeners(): void
    {
        $provider = new class {
            /**
             * @param array<string, mixed> $params
             */
            #[AsTag(name: 'greet', selfClosing: true)]
            #[AsEventListener(event: 'page_rendered', priority: 10)]
            public function sayHello(array $params): string
            {
                $who = is_string($params['who'] ?? null) ? $params['who'] : 'World';

                return 'Hello ' . $who;
            }
        };

        $registry = new TagRegistry();
        $registry->registerFromProvider($provider);

        self::assertTrue($registry->has('greet'));
        self::assertSame(['greet'], $registry->registeredNames());
        self::assertSame('Hello CouchCMS', $registry->dispatch('greet', ['who' => 'CouchCMS']));

        $method = new ReflectionMethod($provider, 'sayHello');
        $attrs = $method->getAttributes(AsEventListener::class);
        self::assertCount(1, $attrs);
        $listener = $attrs[0]->newInstance();
        self::assertSame('page_rendered', $listener->event);
        self::assertSame(10, $listener->priority);
    }

    public function testCompilesAndReloadsCachedTemplateArtifact(): void
    {
        $cacheDir = sys_get_temp_dir() . '/couchcms_tpl_cache_' . bin2hex(random_bytes(4));

        try {
            $compiler = new TemplateCompiler($cacheDir);
            $sourceMtime = time() - 10;

            self::assertFalse($compiler->isFresh('blog.html', $sourceMtime));
            self::assertNull($compiler->loadCompiled('blog.html'));

            $path = $compiler->compileExpression('blog.html', '<h1>Rendered Blog</h1>');
            self::assertFileExists($path);
            self::assertTrue($compiler->isFresh('blog.html', $sourceMtime));
            self::assertSame('<h1>Rendered Blog</h1>', $compiler->loadCompiled('blog.html'));
        } finally {
            array_map(unlink(...), glob($cacheDir . '/*.php') ?: []);
            @rmdir($cacheDir);
        }
    }
}
