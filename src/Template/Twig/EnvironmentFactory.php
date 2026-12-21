<?php

declare(strict_types=1);

namespace CouchCMS\Template\Twig;

use Closure;
use Twig\Environment;
use Twig\TwigFunction;

/**
 * Builds the Twig environment of a site: files from the snippets directory only, compiled into the cache.
 * Templates come from files; nothing a visitor or an editor can enter is ever compiled (no string loader).
 */
final class EnvironmentFactory
{
    /**
     * @param string $root The only directory templates are read from
     * @param Closure(string): bool $isTag Whether a name is a registered Couch tag
     * @param list<string> $storingTags
     * @param array<string, array{callable: callable, markup: bool}> $functions
     */
    public static function create(string $root, string $cacheDir, string $charset, Closure $isTag, array $storingTags, array $functions): Environment
    {
        $environment = new Environment(new SnippetLoader($root), [
            'autoescape' => 'html',
            'cache' => $cacheDir,
            'auto_reload' => true,
            'strict_variables' => false,
            'charset' => $charset,
        ]);

        $extension = new CouchExtension($isTag, $storingTags, $functions);
        $environment->addExtension($extension);

        // Any name Twig does not know is looked up among the Couch tags, so that tags of addons and of the
        // site work without being announced to Twig.
        $environment->registerUndefinedTokenParserCallback(static function (string $name) use ($extension): TagTokenParser|false {
            $tag = $extension->tagName($name);

            return $tag !== null ? new TagTokenParser($name, $tag) : false;
        });
        $environment->registerUndefinedFunctionCallback(static function (string $name) use ($extension): TwigFunction|false {
            return $extension->tagName($name) !== null
                ? new TwigFunction($name, null, ['node_class' => TagFunctionExpression::class, 'is_safe' => ['all']])
                : false;
        });

        return $environment;
    }

    /** Whether Twig itself already uses a name for a function (used when a site registers one). */
    public static function isTwigFunction(string $name): bool
    {
        static $pristine = null;
        $pristine ??= new Environment(new \Twig\Loader\ArrayLoader());

        return $pristine->getFunction($name) !== null;
    }
}
