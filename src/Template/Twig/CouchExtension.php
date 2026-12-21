<?php

declare(strict_types=1);

namespace CouchCMS\Template\Twig;

use Closure;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * What a Twig file gets on top of Twig itself: the Couch tags, Couch's variables, the `set` that writes to
 * them, escaping that knows about stored entities, and the functions a site registers.
 */
final class CouchExtension extends AbstractExtension
{
    /** Every Couch tag is also reachable with this prefix, for the names Twig uses itself (date, block, …). */
    public const string PREFIX = 'cms_';

    /**
     * @param Closure(string): bool $isTag
     * @param list<string> $storingTags Tags that keep their content for a later request
     * @param array<string, array{callable: callable, markup: bool}> $functions Functions registered by the site
     */
    public function __construct(
        private readonly Closure $isTag,
        private readonly array $storingTags,
        private readonly array $functions,
    ) {}

    /**
     * The time behind which a compiled template is out of date: the newest file of the compile-time side
     * (this directory), not of this class only. A change in how a tag is compiled has to reach the templates
     * that are cached already.
     */
    public function getLastModified(): int
    {
        $newest = parent::getLastModified();
        foreach (glob(__DIR__ . '/*.php') ?: [] as $file) {
            $newest = max($newest, (int) filemtime($file));
        }

        return $newest;
    }

    /** The Couch tag a name in a template stands for, or null. */
    public function tagName(string $name): ?string
    {
        if (($this->isTag)($name)) {
            return $name;
        }
        if (str_starts_with($name, self::PREFIX) && ($this->isTag)(substr($name, strlen(self::PREFIX)))) {
            return substr($name, strlen(self::PREFIX));
        }

        return null;
    }

    public function getTokenParsers(): array
    {
        return [new SetTokenParser()];
    }

    public function getNodeVisitors(): array
    {
        return [new VariableVisitor(), new EscapeVisitor(), new StoredPartsVisitor($this->storingTags)];
    }

    public function getFilters(): array
    {
        return [new TwigFilter(EscapeVisitor::FILTER, HtmlEscaper::escape(...), ['is_safe' => ['all']])];
    }

    public function getFunctions(): array
    {
        $functions = [
            new TwigFunction('embed', [\KTwig::class, 'embed'], ['needs_context' => true, 'is_variadic' => true, 'is_safe' => ['all']]),
            new TwigFunction('var', [\KTwig::class, 'get'], ['needs_context' => true]),
            new TwigFunction('set_var', [\KTwig::class, 'set']),
        ];
        foreach ($this->functions as $name => $function) {
            $functions[] = new TwigFunction($name, $function['callable'], $function['markup'] ? ['is_safe' => ['all'], 'node_class' => MarkupFunctionExpression::class] : []);
        }

        return $functions;
    }
}
