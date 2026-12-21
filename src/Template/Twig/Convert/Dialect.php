<?php

declare(strict_types=1);

namespace CouchCMS\Template\Twig\Convert;

use Closure;
use CouchCMS\Template\Twig\CouchExtension;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

/**
 * How a Couch tag is written in a Twig file: under its own name, or with the prefix `cms_` where Twig
 * uses the name itself.
 */
final class Dialect
{
    /** Words of Twig's expressions: never a function, a variable or the name of a parameter. */
    public const array WORDS = ['not', 'and', 'or', 'xor', 'in', 'is', 'matches', 'true', 'false', 'null', 'none', 'same', 'starts', 'ends', 'has'];

    /** What the Couch extension adds to Twig under a fixed name. */
    private const array OWN_FUNCTIONS = ['embed', 'var', 'set_var'];

    /** @var array<string, true> */
    private array $twigTags = [];

    /** @var array<string, true> */
    private array $twigFunctions = [];

    /**
     * @param Closure(string): bool $isTag Whether a name is a registered Couch tag
     * @param list<string> $siteFunctions  Functions the site registered for Twig files
     */
    public function __construct(private readonly Closure $isTag, array $siteFunctions = [])
    {
        $twig = new Environment(new ArrayLoader());
        foreach ($twig->getTokenParsers() as $parser) {
            $this->twigTags[$parser->getTag()] = true;
        }
        // (words that belong to a tag of Twig without being one)
        $this->twigTags['else'] = $this->twigTags['elseif'] = true;
        foreach (array_keys($twig->getFunctions()) as $name) {
            $this->twigFunctions[(string) $name] = true;
        }
        foreach ([...self::OWN_FUNCTIONS, ...$siteFunctions] as $name) {
            $this->twigFunctions[$name] = true;
        }
    }

    public function isTag(string $name): bool
    {
        return preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) === 1 && ($this->isTag)($name);
    }

    /** The name of the block form: {% name … %}…{% endname %}. */
    public function block(string $tag): string
    {
        return isset($this->twigTags[$tag]) || in_array($tag, self::WORDS, true) ? CouchExtension::PREFIX . $tag : $tag;
    }

    /** The name of the function form: {{ name(…) }}. */
    public function function(string $tag): string
    {
        return isset($this->twigTags[$tag]) || isset($this->twigFunctions[$tag]) || in_array($tag, self::WORDS, true)
            ? CouchExtension::PREFIX . $tag
            : $tag;
    }

    /** Whether a name can be written as it is: as a variable, or left of the `=` of a parameter. */
    public static function isName(string $name): bool
    {
        return preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) === 1
            && !in_array(strtolower($name), self::WORDS, true)
            && !in_array($name, ['_self', '_context', '_charset'], true);
    }

    /** A string constant. (Twig reads backslash sequences in both kinds of quotes.) */
    public static function string(string $value): string
    {
        return "'" . str_replace(['\\', "'"], ['\\\\', "\\'"], $value) . "'";
    }
}
