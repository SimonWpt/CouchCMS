<?php

declare(strict_types=1);

namespace CouchCMS\Template\Twig\Convert;

/**
 * What the converter knows about the site beyond the file it is converting: which snippets have a Twig
 * version, which variables get a new name, and what the variables hold.
 */
final readonly class Site
{
    /**
     * Variables of Couch whose value cannot hold a character that escaping would change: ids, counts,
     * flags, dates, the names Couch itself restricts to letters, digits, "-" and "_", and the links made
     * of the address of the site and such names.
     */
    private const string PLAIN = '/^k_(?:count|level|depth|pos|(?:[a-z0-9_]+_)?(?:id|count|level|date|timestamp)|(?:[a-z0-9_]+_)?(?:is|has)_[a-z0-9_]+'
        . '|(?:total|paginated|first|last|current|absolute|record)_[a-z0-9_]+'
        . '|(?:page|template|folder|user|route|parent|sub_template)_name|page_foldername|site_charset|year|month|day'
        . '|(?:site|admin|page|template|folder)_link)$/';

    /** What Couch marks as HTML itself, whatever the template defines (the calls of mark_markup() in couch/). */
    private const array MARKUP = ['k_content', 'k_comment', 'k_search_title', 'k_search_excerpt', 'k_error', 'k_persist_error'];

    /**
     * @param array<string, string> $twins   legacy snippet => its Twig version, both relative to the snippets folder
     * @param array<string, string> $renames variable as written => its name in Twig files
     * @param list<string> $markup           fields that hold HTML (richtext, nicedit)
     * @param list<string> $spaced           variables with text that may begin or end with white space
     * @param list<string> $arrays           variables the templates fill with an array
     * @param list<string> $shared           legacy snippets that have the name of their Twig version in common with another one
     */
    public function __construct(
        public array $twins = [],
        public array $renames = [],
        public array $markup = [],
        public array $spaced = [],
        public array $arrays = [],
        public array $shared = [],
    ) {}

    /** The name `embed` uses for a file of the snippets folder. */
    public static function snippet(string $name): string
    {
        $name = str_replace('\\', '/', trim($name));
        while (str_starts_with($name, './')) {
            $name = substr($name, 2);
        }

        return ltrim($name, '/');
    }

    public function twin(string $legacy): ?string
    {
        return $this->twins[self::snippet($legacy)] ?? null;
    }

    /** Whether it is open which snippet the Twig file of this name was made from. */
    public function isShared(string $legacy): bool
    {
        return in_array(self::snippet($legacy), $this->shared, true);
    }

    public function rename(string $variable): ?string
    {
        return $this->renames[$variable] ?? null;
    }

    /** Whether Couch hands the value over marked as HTML: `{{ name }}` puts it out as it is. */
    public function isMarkup(string $variable): bool
    {
        return in_array($variable, self::MARKUP, true) || in_array($variable, $this->markup, true);
    }

    public function isSpaced(string $variable): bool
    {
        return in_array($variable, $this->spaced, true) && !$this->isArray($variable);
    }

    public function isArray(string $variable): bool
    {
        return in_array($variable, $this->arrays, true);
    }

    /** Whether escaping cannot change the value. */
    public function isPlain(string $variable): bool
    {
        return preg_match(self::PLAIN, $variable) === 1;
    }
}
